<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\EnrollmentConfirmed;
use App\Models\Course;
use App\Models\EnrollmentIntent;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use App\Services\Admin\InstallmentPlans;
use App\Support\Currency;
use App\Support\EnrollmentStatus;
use App\Support\Payments\CourseLock;
use App\Support\Payments\GatewayManager;
use App\Support\Payments\GatewaySettings;
use App\Support\Payments\GatewayUnavailableException;
use App\Support\Payments\PaidAmount;
use App\Support\Payments\PaymentSettlement;
use App\Support\Payments\PlatformCurrencyLock;
use App\Support\Payments\PriceContext;
use App\Support\Payments\StudentPaymentLock;
use App\Support\Payments\WithdrawnEnrollmentPayment;
use App\Support\SignInSession;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PaymentController extends Controller
{
    private function issueVerifyState(Payment $payment): string
    {
        $plain = (string) Str::random(64);
        $payment->verify_token_hash = hash('sha256', $plain);
        $payment->verify_token_used_at = null;

        return $plain;
    }

    private function appendQuery(string $url, array $params): string
    {
        $sep = str_contains($url, '?') ? '&' : '?';

        return $url . $sep . http_build_query($params);
    }

    private function getEnrollmentFee(): float
    {
        $raw = Setting::getValue('enrollment_fee', '0');

        return max(0.0, (float) $raw);
    }

    private function resolveFrontendBaseUrl(Request $request): ?string
    {
        $origin = $request->headers->get('Origin');
        $allowedOrigins = config('cors.allowed_origins', []);

        if (is_string($allowedOrigins)) {
            $allowedOrigins = array_filter(array_map('trim', explode(',', $allowedOrigins)));
        }

        if (is_string($origin) && $origin !== '' && in_array($origin, $allowedOrigins, true)) {
            return rtrim($origin, '/');
        }

        $frontendUrl = rtrim(trim((string) config('app.frontend_url')), '/');

        // Only a full web address can bring the payer back after checkout.
        $scheme = strtolower((string) parse_url($frontendUrl, PHP_URL_SCHEME));
        $isWebAddress = in_array($scheme, ['http', 'https'], true) && parse_url($frontendUrl, PHP_URL_HOST);

        return $isWebAddress ? $frontendUrl : null;
    }

    public function index(Request $request)
    {
        // Payments are admin-only for this management view.
        if (! $request->user() || ! $request->user()->isAdmin()) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        $limit = (int) $request->query('limit', 100);
        $limit = max(1, min($limit, 500));

        $query = Payment::query()->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        $payments = $query->limit($limit)->get();

        return response()->json([
            'data' => $payments,
        ]);
    }

    public function studentIndex(Request $request)
    {
        $payments = Payment::query()
            ->where('student_id', $request->user()->id)
            ->latest()
            ->get([
                'id',
                'course_id',
                'amount',
                'currency',
                'status',
                'payment_type',
                'created_at',
            ]);

        return response()->json($payments);
    }

    public function initiate(Request $request)
    {
        $validated = $request->validate([
            'enrollment_intent_id' => 'nullable|uuid|exists:enrollment_intents,id',
            'course_id' => 'required|uuid',
            'payment_type' => 'nullable|in:enrollment_fee,full,balance',
        ]);

        $paymentType = (string) ($validated['payment_type'] ?? 'enrollment_fee');

        // This route is public (guest checkout uses an enrollment intent), so the default guard
        // does not read bearer tokens: the Sanctum guard has to be asked explicitly.
        /** @var User|null $authUser */
        $authUser = $request->user('sanctum');

        // Whose payments this concerns. Read before the transactions, each of which must lock
        // that student before it reads anything else.
        $payerId = ! empty($validated['enrollment_intent_id'])
            ? EnrollmentIntent::query()->whereKey((string) $validated['enrollment_intent_id'])->value('user_id')
            : $authUser?->id;

        // The platform currency's lock row has to exist before any transaction takes the lock.
        PlatformCurrencyLock::ensureRow();

        $plan = fn () => $this->planPayment($request, $validated, $paymentType, $authUser, $payerId);

        // 1. Check the request and work out the amount.
        $planned = DB::transaction($plan, 3);
        if ($planned instanceof JsonResponse) {
            return $planned;
        }

        // 2. Open the checkout. No row is locked while the provider is asked, so confirmations
        //    and account changes are not held up by it.
        $payment = $this->openCheckout($planned, $paymentType);
        if ($payment instanceof JsonResponse) {
            return $payment;
        }

        // 3. Record it, unless what was priced has changed in the meantime. A checkout that is
        //    not recorded is never shown to the payer.
        return DB::transaction(function () use ($plan, $planned, $payment) {
            $current = $plan();
            if ($current instanceof JsonResponse) {
                return $current;
            }

            // The total as well as the amount: an enrolment fee is the same whatever the course costs.
            foreach (['amount_minor', 'currency', 'gateway', 'agreed_total_minor'] as $term) {
                if ($current[$term] !== $planned[$term]) {
                    return response()->json([
                        'message' => 'Your balance changed while the payment was starting. Please try again.',
                        'code' => 'BALANCE_CHANGED',
                    ], 409);
                }
            }

            $this->replacePendingPayments($current);

            // A copy, so that a repeated attempt after a deadlock starts from an unsaved record.
            $record = clone $payment;
            $record->save();

            // Persist selected course + payment linkage for resume-safe onboarding.
            if ($intent = $current['intent']) {
                $intent->state = 'awaiting_payment';
                $intent->course_id = (string) $record->course_id;
                $intent->payment_id = (string) $record->id;
                $intent->reference = (string) $record->reference;
                $intent->save();
            }

            return response()->json([
                'authorization_url' => $record->payment_url,
                'payment_url' => $record->payment_url,
            ]);
        }, 3);
    }

    /**
     * Whether this payment may start, and for how much. Call inside a transaction: it locks the
     * student first, so what it reads stays true until the transaction ends.
     *
     * @return JsonResponse|array{user: User, intent: ?EnrollmentIntent, course: Course, amount: float,
     *     amount_minor: int, agreed_total_minor: int, currency: string, gateway: string, frontend_url: string}
     */
    private function planPayment(
        Request $request,
        array $validated,
        string $paymentType,
        ?User $authUser,
        int|string|null $payerId,
    ): JsonResponse|array {
        $locked = $payerId !== null ? StudentPaymentLock::acquire($payerId) : null;

        $intent = null;
        $user = null;

        if (! empty($validated['enrollment_intent_id'])) {
            /** @var EnrollmentIntent $intent */
            $intent = EnrollmentIntent::query()
                ->where('id', (string) $validated['enrollment_intent_id'])
                ->lockForUpdate()
                ->firstOrFail();

            // A signed-in caller may only act on their own enrollment.
            if ($authUser && (int) $authUser->id !== (int) $intent->user_id) {
                return $this->accountMismatch();
            }

            /** @var User $user */
            $user = $locked ?? User::query()->findOrFail($intent->user_id);
        } else {
            $user = $locked;
            if (! $authUser || ! $user) {
                return response()->json(['message' => 'Unauthorized'], 401);
            }
        }

        if (! $user->isStudent()) {
            return response()->json(['message' => 'Only student accounts can make enrollment payments.'], 403);
        }

        if ($user->isAccountRestricted()) {
            return response()->json([
                'message' => 'This account is restricted. Please contact an administrator.',
                'code' => 'ACCOUNT_RESTRICTED',
            ], 403);
        }

        // Shared lock on the platform currency, last in the order student, intent, currency, held to
        // the end of this transaction: a platform currency change waits for the payment being
        // recorded here, and a payment waits for a change in progress. See PlatformCurrencyLock.
        $platformCurrencyRow = PlatformCurrencyLock::shared();

        if (! $intent) {
            // Without an intent this is the signed-in portal flow, for activated students only.
            if ((string) ($user->status ?? 'active') !== 'active' || ! $user->has_active_enrollment) {
                return response()->json([
                    'message' => 'Continue your enrollment to access this page.',
                    'next_step' => 'select-course',
                ], 403);
            }

            $enrolled = DB::table('enrollments')
                ->where('student_id', $user->id)
                ->where('course_id', (string) $validated['course_id'])
                ->exists();

            if ($enrolled && $paymentType === 'enrollment_fee') {
                return response()->json([
                    'message' => 'You are already enrolled in this course. Pay the outstanding balance instead.',
                    'code' => 'ALREADY_ENROLLED',
                ], 422);
            }
        }

        // Backend resolves the active gateway from admin settings, then server configuration.
        $gatewayName = strtolower(trim(GatewaySettings::activeGateway()));
        $frontendUrl = $this->resolveFrontendBaseUrl($request);

        // Checked before any record is changed, so a misconfigured server leaves earlier
        // pending payments as they were.
        $configurationError = match (true) {
            $gatewayName === 'bulkclix' => [501, 'Bulkclix payment initialization is not configured on the server.'],
            $gatewayName !== 'paystack' => [502, 'Unsupported payment gateway.'],
            GatewaySettings::paystackSecretKey() === '' => [502, 'Paystack is not configured.'],
            $frontendUrl === null => [500, 'FRONTEND_URL is not configured.'],
            default => null,
        };

        if ($configurationError) {
            [$status, $message] = $configurationError;
            Log::error('Payment could not start because of server configuration.', ['reason' => $message]);

            return response()->json(['message' => $message], $status);
        }

        // Onboarding initiation (intent-based) rules:
        // students without an active enrollment must be able to select a course and pay.
        if ($intent) {
            $status = (string) ($user->status ?? 'active');
            $hasActiveEnrollment = (bool) ($user->has_active_enrollment ?? false);

            if ($status !== 'pending' && $hasActiveEnrollment) {
                return response()->json([
                    'message' => 'User is already active and enrolled.',
                ], 422);
            }

            // If the account is incomplete but not explicitly marked pending (legacy/seeded data),
            // normalize it to pending so downstream logic is consistent.
            if ($status !== 'pending' && ! $hasActiveEnrollment) {
                $user->status = 'pending';
                $user->save();
            }
        }

        // Enrollment intent must be in a resumable state.
        if ($intent && ! in_array((string) $intent->state, ['awaiting_course', 'awaiting_payment'], true)) {
            return response()->json([
                'message' => 'Enrollment intent is not available for payment.',
            ], 422);
        }

        // Shared lock on the course, last in the order student, intent, currency, course, held to the
        // end of this transaction: an edit of the course's price or currency waits for the payment
        // recorded here, and this payment waits for an edit in progress and then reads what it
        // wrote. See CourseLock. The provider is not called while it is held (see initiate()).
        /** @var Course $course */
        $course = CourseLock::shared($validated['course_id']);
        $isPublished = (bool) ($course->published ?? false);
        if (! $isPublished && $course->status !== 'published') {
            return response()->json([
                'message' => 'Course is not available for enrollment.',
            ], 422);
        }

        // A withdrawn enrolment is closed. Nothing new is charged against it, whatever the payment
        // type; an administrator must reinstate it first.
        $currentRow = DB::table('enrollments')
            ->where('student_id', $user->id)
            ->where('course_id', (string) $course->id)
            ->first();
        if (EnrollmentStatus::isWithdrawn($currentRow)) {
            return response()->json([
                'message' => 'Your enrolment in this course has ended. Please contact an administrator.',
                'code' => 'ENROLLMENT_WITHDRAWN',
            ], 422);
        }

        // Read under the lock above, not from the cache: the cache is flushed only after a currency
        // change commits, so it can still hold the old currency when the lock is released.
        $defaultCurrency = PlatformCurrencyLock::inForce($platformCurrencyRow)
            ?? throw new RuntimeException('Platform currency is not configured. Set PLATFORM_CURRENCY or update platform settings.');
        $currency = Currency::normalize((string) ($course->currency ?: $defaultCurrency)) ?: $defaultCurrency;

        // The total this payment is started against: what the enrolment agreed, which no price edit
        // changes, or, with no enrolment yet, the course price now. Recorded on the payment.
        $agreedTotal = $currentRow ? (float) $currentRow->total_price : (float) $course->price;

        // An enrolment with no recorded price (legacy data) is left as it is until someone has looked
        // at it: nothing is charged against it, because it cannot be said what that would pay for.
        if ($currentRow && $agreedTotal <= 0 && ((float) $course->price > 0 || (float) ($currentRow->balance_due ?? 0) > 0)) {
            return response()->json([
                'message' => 'The price of your enrolment needs to be checked before you can pay. Please contact an administrator.',
                'code' => 'ENROLLMENT_PRICE_UNDER_REVIEW',
            ], 422);
        }

        // Compute amount to charge (backend-authoritative).
        if ($paymentType === 'enrollment_fee') {
            $amount = min($this->getEnrollmentFee(), $agreedTotal);
        } else {
            // "balance" needs an enrollment. "full" pays the remaining balance if there is one,
            // otherwise the total price.
            $amount = $currentRow
                ? (float) ($currentRow->balance_due ?? 0)
                : ($paymentType === 'full' ? $agreedTotal : 0.0);
        }

        $amount = max(0.0, (float) $amount);

        if ($amount <= 0) {
            return response()->json([
                'message' => 'There is no payable amount for this enrollment.',
            ], 422);
        }

        return [
            'user' => $user,
            'intent' => $intent,
            'course' => $course,
            'amount' => $amount,
            'amount_minor' => (int) round($amount * 100),
            'agreed_total_minor' => (int) round($agreedTotal * 100),
            'currency' => $currency,
            'gateway' => $gatewayName,
            'frontend_url' => (string) $frontendUrl,
        ];
    }

    /** Asks the provider for a checkout page. Returns the payment to record, not yet saved. */
    private function openCheckout(array $plan, string $paymentType): JsonResponse|Payment
    {
        $reference = (string) Str::uuid();
        $gatewayName = $plan['gateway'];

        $payment = new Payment;
        $payment->id = (string) Str::uuid();
        $payment->student_id = $plan['user']->id;
        $payment->course_id = $plan['course']->id;
        $payment->amount = $plan['amount'];
        $payment->amount_minor = $plan['amount_minor'];
        $payment->currency = $plan['currency'];
        $payment->status = 'pending';
        $payment->payment_method = $gatewayName;
        $payment->paystack_reference = $reference;
        $payment->reference = $reference;
        $payment->gateway = $gatewayName;
        $payment->payment_type = $paymentType;
        if (PriceContext::supported()) {
            $payment->agreed_total_minor = $plan['agreed_total_minor'];
        }

        // Protect verify(): include a server-generated state token in the callback URL.
        $state = $this->issueVerifyState($payment);

        $metadata = [
            'course_id' => (string) $plan['course']->id,
            'user_id' => (string) $plan['user']->id,
        ];

        if ($plan['intent']) {
            $metadata['enrollment_intent_id'] = (string) $plan['intent']->id;
        }

        try {
            $result = GatewayManager::resolve($gatewayName)->initialize([
                'email' => $plan['user']->email,
                'amount' => $plan['amount_minor'],
                'currency' => $plan['currency'],
                'reference' => $reference,
                'callback_url' => $this->appendQuery($plan['frontend_url'] . '/enrollment-success', ['state' => $state]),
                'metadata' => $metadata,
            ]);
        } catch (ConnectionException) {
            return response()->json(['message' => 'Unable to reach the payment provider.'], 502);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $gatewayName === 'bulkclix' ? 501 : 502);
        }

        $paymentUrl = $result['authorization_url'] ?? null;
        if (! $paymentUrl) {
            return response()->json(['message' => 'Payment URL was not generated.'], 502);
        }

        if ($gatewayName === 'paystack' && array_key_exists('raw', $result)) {
            $payment->paystack_response = is_array($result['raw']) ? $result['raw'] : null;
        }
        $payment->payment_url = $paymentUrl;

        return $payment;
    }

    /**
     * Always start a new payment: earlier pending ones are marked failed, so the wrong amount is
     * not paid by accident (a later confirmation from the provider is still honoured). Call only
     * after planPayment() in the same transaction.
     */
    private function replacePendingPayments(array $plan): void
    {
        $intent = $plan['intent'];

        $earlier = Payment::query()->where('status', 'pending');

        if ($intent) {
            // Onboarding: the payment this intent points at.
            $earlier->whereKey((string) $intent->payment_id);
        } else {
            // Signed-in: every pending payment of this student for this course.
            $earlier->where('student_id', $plan['user']->id)->where('course_id', $plan['course']->id);
        }

        // Found by an ordinary read and updated by primary key: see StudentPaymentLock.
        $ids = $earlier->pluck('id');
        if ($ids->isNotEmpty()) {
            Payment::query()->whereKey($ids->all())->where('status', 'pending')->update(['status' => 'failed']);
        }
    }

    private function accountMismatch(): JsonResponse
    {
        return response()->json([
            'message' => 'You are signed in to a different account. Sign out to continue.',
            'code' => 'ACCOUNT_MISMATCH',
        ], 403);
    }

    public function verify(Request $request)
    {
        $validated = $request->validate([
            'reference' => 'required|string|max:255',
            'state' => 'nullable|string|max:255',
            'enrollment_intent_id' => 'nullable|uuid|exists:enrollment_intents,id',
        ]);

        $reference = $validated['reference'];

        /** @var Payment|null $payment */
        $payment = Payment::query()
            ->where('reference', $reference)
            ->orWhere('paystack_reference', $reference)
            ->first();

        if (! $payment) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        // Ownership & anti-token-minting guard.
        // Public route: ask the Sanctum guard explicitly so a signed-in owner is recognised.
        /** @var User|null $authUser */
        $authUser = $request->user('sanctum');
        if ($authUser) {
            if ((int) $authUser->id !== (int) $payment->student_id) {
                return $this->accountMismatch();
            }

            if (! $authUser->isStudent()) {
                throw new \Illuminate\Auth\Access\AuthorizationException;
            }
        } else {
            $state = (string) ($validated['state'] ?? '');

            // New flow: require state token and ensure it's not reused.
            if (! empty($payment->verify_token_hash)) {
                if ($state === '' || ! hash_equals((string) $payment->verify_token_hash, hash('sha256', $state))) {
                    throw new \Illuminate\Auth\Access\AuthorizationException;
                }

                if (! empty($payment->verify_token_used_at)) {
                    return response()->json([
                        'code' => 'VERIFY_LINK_USED',
                        'message' => 'This verification link was already used. Please log in to continue.',
                    ], 409);
                }
            } else {
                // Legacy fallback: allow verification only if caller proves knowledge of the enrollment intent.
                $intentId = (string) ($validated['enrollment_intent_id'] ?? '');
                if ($intentId === '') {
                    throw new \Illuminate\Auth\Access\AuthorizationException;
                }

                /** @var EnrollmentIntent $intent */
                $intent = EnrollmentIntent::query()->findOrFail($intentId);
                $intentMatches = (int) $intent->user_id === (int) $payment->student_id && (string) $intent->reference === (string) $reference;
                if (! $intentMatches) {
                    throw new \Illuminate\Auth\Access\AuthorizationException;
                }
            }
        }

        try {
            $outcome = PaymentSettlement::settle($payment, $reference);
        } catch (GatewayUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        } catch (QueryException $e) {
            // QueryException extends RuntimeException: do not report database errors as gateway errors.
            throw $e;
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 501);
        }

        if ($outcome !== PaymentSettlement::SUCCESSFUL) {
            return response()->json(match ($outcome) {
                PaymentSettlement::PENDING => [
                    'message' => 'Payment has not been completed yet.',
                    'code' => 'PAYMENT_PENDING',
                ],
                PaymentSettlement::AMOUNT_MISMATCH => ['message' => 'Payment amount mismatch.'],
                PaymentSettlement::CURRENCY_MISMATCH => ['message' => 'Payment currency mismatch.'],
                default => ['message' => 'Payment verification failed.'],
            }, 402);
        }

        $user = User::query()->find($payment->student_id);
        if (! $user || ! $user->isStudent()) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        $course = Course::query()->find($payment->course_id);
        if (! $course) {
            return response()->json(['message' => 'Course not found for payment.'], 404);
        }

        // The redirect link signs a guest in at most once. Claiming it with one conditional update
        // stops two concurrent requests from both receiving a token. A signed-in owner also
        // consumes the link, because it is no longer needed.
        $claimed = Payment::query()
            ->whereKey($payment->getKey())
            ->whereNull('verify_token_used_at')
            ->update(['verify_token_used_at' => now()]);

        // Only mint a new token for unauthenticated verification flows, and only for active students.
        $token = null;
        if (! $authUser) {
            if (! $claimed) {
                return response()->json([
                    'code' => 'VERIFY_LINK_USED',
                    'message' => 'This verification link was already used. Please log in to continue.',
                ], 409);
            }

            if ($user->isStudent() && $user->status === 'active') {
                // Null if the account was closed in the meantime: paid, but not signed in.
                $token = SignInSession::issue($user);
            }
        }

        return response()->json([
            'user' => $user,
            'token' => $token,
            'course' => [
                'id' => (string) $course->id,
                'start_date' => $course->start_date ? $course->start_date->toISOString() : null,
            ],
        ]);
    }

    public static function fulfillPayment(Payment $payment, string $reference, User $user, Course $course): void
    {
        [$enrollmentId, $withdrawn] = DB::transaction(function () use ($payment, $user, $course, $reference) {
            // Lock the student first so concurrent fulfilments for one student run one at a time.
            $student = StudentPaymentLock::acquire($user->getKey())
                ?? throw (new ModelNotFoundException)->setModel(User::class, [$user->getKey()]);

            // Only an existing row is locked, and by its key: see StudentPaymentLock.
            $existingId = DB::table('enrollments')
                ->where('student_id', $user->id)
                ->where('course_id', $course->id)
                ->value('id');
            $existing = $existingId
                ? DB::table('enrollments')->where('id', $existingId)->lockForUpdate()->first()
                : null;
            $enrollmentId = $existing ? (string) $existing->id : (string) Str::uuid();

            // An existing enrolment keeps its agreed total. A new one takes the total this payment was
            // started against, not the course price now (see PriceContext).
            [$totalPrice, $fromCourse] = $existing
                ? [(float) $existing->total_price, false]
                : PriceContext::totalForNewEnrollment($payment, $course);

            // Legacy rows with no price: the money is recorded, but they are not turned into paid or
            // unpaid ones. Their balance and payment status stay as they are until someone decides.
            $unpriced = $existing && $totalPrice <= 0;

            // Recompute paid amount from authoritative successful payments to avoid double-counting
            // when verify() is called multiple times for the same reference.
            // Only payments in the course's currency count: amounts in different currencies are never added.
            $totalPaid = PaidAmount::forCourse($user->id, $course, $payment->currency);

            $balanceDue = max(0.0, $totalPrice - $totalPaid);
            $isPaidInFull = $balanceDue <= 0.0;

            $deadline = null;
            if ($existing && isset($existing->payment_deadline) && $existing->payment_deadline) {
                $deadline = $existing->payment_deadline;
            } elseif ($course->start_date) {
                $deadline = $course->start_date;
            }

            // A withdrawn enrolment still records what was paid (the money is real and stays
            // visible), but a payment never brings it back to life: only an administrator can.
            $withdrawn = EnrollmentStatus::isWithdrawn($existing);

            if (! $existing) {
                DB::table('enrollments')->insert([
                    'id' => $enrollmentId,
                    'student_id' => $user->id,
                    'course_id' => (string) $course->id,
                    'payment_id' => (string) $payment->id,
                    'enrolled_at' => now(),
                    'payment_status' => $isPaidInFull ? 'paid' : 'pending',
                    'amount_paid' => $totalPaid,
                    'total_price' => $totalPrice,
                    'balance_due' => $balanceDue,
                    'payment_deadline' => $deadline,
                    // Manual restriction flag. Overdue blocking is derived at request time (CourseAccess).
                    'access_locked' => false,
                    'confirmation_sent_at' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ] + (EnrollmentStatus::supported() ? ['status' => 'active', 'activated_at' => now()] : []));

                // From the course's active plan, for the total this enrolment was agreed at.
                app(InstallmentPlans::class)->generateForNewEnrollment($enrollmentId, $course, (int) round($totalPrice * 100), $student);
            } else {
                DB::table('enrollments')
                    ->where('id', $existing->id)
                    ->update([
                        'amount_paid' => $totalPaid,
                        // access_locked is deliberately not written: payments never change a manual restriction.
                        'payment_id' => (string) ($payment->id),
                        'updated_at' => now(),
                    ] + ($unpriced ? [] : [
                        // total_price is not written: the agreed total never changes here.
                        'payment_status' => $isPaidInFull ? 'paid' : 'pending',
                        'balance_due' => $balanceDue,
                        'payment_deadline' => $deadline,
                    ]) + (EnrollmentStatus::supported() && ($existing->status ?? null) === 'pending'
                        ? ['status' => 'active', 'activated_at' => $existing->activated_at ?? now()]
                        : []));
            }

            self::flagPriceProblems($payment, $student, $enrollmentId, $unpriced, $existing ? $totalPrice : null, $fromCourse, (float) $course->price);

            if ($withdrawn) {
                // Recorded, but never silent: an administrator has to decide what happens to the money.
                WithdrawnEnrollmentPayment::flag($payment, $enrollmentId, $student, $course);
            }

            if (! $withdrawn) {
                // Activates onboarding accounts. An administratively restricted status is left as it is.
                if (! $student->isAccountRestricted()) {
                    $student->status = 'active';
                }
                $student->has_active_enrollment = true;
                $student->save();
            }

            // Mark the newest matching enrollment intent completed (resume-safe).
            $intent = EnrollmentIntent::query()
                ->where('user_id', $user->id)
                ->whereIn('state', ['awaiting_course', 'awaiting_payment'])
                ->where(function ($q) use ($course, $payment, $reference) {
                    $q->where('course_id', (string) $course->id)
                        ->orWhereNull('course_id');

                    $q->orWhere('payment_id', (string) $payment->id)
                        ->orWhere('reference', (string) $reference);
                })
                ->latest('created_at')
                ->first();

            if ($intent) {
                $intent->state = 'completed';
                $intent->course_id = (string) $course->id;
                $intent->payment_id = (string) $payment->id;
                $intent->reference = (string) $reference;
                $intent->save();
            }

            return [$enrollmentId, $withdrawn];
        });

        // Nobody is told they are enrolled in a course they were withdrawn from.
        if (! $withdrawn) {
            self::queueConfirmationOnce($user, $course, $enrollmentId);
        }
    }

    /**
     * Says out loud what settlement would otherwise leave unnoticed about a payment's price. Nothing
     * is repriced: each case is a flagged review for an administrator.
     *
     * @param  ?float  $existingTotal  the agreed total of an enrolment that was already there
     */
    private static function flagPriceProblems(Payment $payment, User $student, string $enrollmentId, bool $unpriced, ?float $existingTotal, bool $fromCourse, float $coursePrice): void
    {
        $facts = ['enrollment_id' => $enrollmentId];

        if ($unpriced) {
            PriceContext::flag($payment, PriceContext::NO_PRICE_ON_ENROLLMENT,
                'The payment was recorded; the balance and payment status were not changed. Establish what the student agreed to pay.',
                $facts, $student);

            return;
        }

        $recorded = PriceContext::recordedMinor($payment);
        if ($existingTotal !== null) {
            $agreed = (int) round($existingTotal * 100);
            if ($recorded !== null && $recorded !== $agreed) {
                PriceContext::flag($payment, PriceContext::DIFFERS,
                    "It was started against a total of {$recorded} but the enrolment was agreed at {$agreed} (minor units). The enrolment was not repriced.",
                    $facts + ['payment_total_minor' => $recorded, 'enrollment_total_minor' => $agreed], $student);
            }

            return;
        }

        // Only once the column exists: before that, every payment is without it.
        if ($fromCourse && PriceContext::supported()) {
            PriceContext::flag($payment, PriceContext::NOT_RECORDED,
                'The enrolment was priced at the course price at confirmation. Check that is what the student agreed to pay.',
                $facts, $student);
        }

        // An older "full" payment, settled for its own amount. Where that is not the price now, the
        // price normally changed after checkout, but only a person can confirm it.
        $priceNow = (int) round($coursePrice * 100);
        if (! $fromCourse && $recorded === null && $payment->amountMinor() !== $priceNow) {
            PriceContext::flag($payment, PriceContext::NOT_RECORDED,
                'The enrolment was priced at the amount of this payment, which is not the course price now. Check that is what the student agreed to pay.',
                $facts + ['payment_total_minor' => $payment->amountMinor(), 'course_price_minor' => $priceNow], $student);
        }
    }

    private static function queueConfirmationOnce(User $user, Course $course, string $enrollmentId): void
    {
        // By primary key: see StudentPaymentLock.
        $enrollment = fn () => DB::table('enrollments')->where('id', $enrollmentId);

        // Claim the email with one conditional update so only one caller ever queues it.
        $claimed = $enrollment()
            ->whereNull('confirmation_sent_at')
            ->update(['confirmation_sent_at' => now(), 'updated_at' => now()]);

        if (! $claimed) {
            return;
        }

        // Queue only once any surrounding transaction has committed.
        DB::afterCommit(function () use ($user, $course, $enrollment) {
            try {
                Mail::to($user->email)->queue(new EnrollmentConfirmed(
                    courseName: (string) $course->title,
                    startDate: $course->start_date ? (string) $course->start_date : null,
                ));
            } catch (Throwable $e) {
                // The payment stands. Release the claim so a later verification retries the email.
                $enrollment()->update(['confirmation_sent_at' => null]);
                report($e);
            }
        });
    }
}
