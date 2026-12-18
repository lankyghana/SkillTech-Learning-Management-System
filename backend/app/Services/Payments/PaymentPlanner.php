<?php

namespace App\Services\Payments;

use App\Models\Course;
use App\Models\EnrollmentIntent;
use App\Models\Setting;
use App\Models\User;
use App\Services\Discounts\DiscountApplication;
use App\Services\Discounts\DiscountPricing;
use App\Services\Discounts\DiscountRefusal;
use App\Support\Currency;
use App\Support\EnrollmentStatus;
use App\Support\Payments\CourseLock;
use App\Support\Payments\FrontendUrl;
use App\Support\Payments\GatewaySettings;
use App\Support\Payments\PlatformCurrencyLock;
use App\Support\Payments\StudentPaymentLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Whether a payment may start, and for how much (#99).
 *
 * Call {@see plan()} inside a transaction: it locks the student first, then the enrolment intent,
 * the platform currency and the course, in that order and held to the end of the transaction, so
 * what it reads stays true until the transaction ends. The steps below run in a fixed order, and
 * the order matters: it decides which refusal a payer sees and what is written before one.
 *
 * It refuses by returning a {@see PaymentRefusal}, never by throwing, so that anything written
 * before a refusal is committed with the transaction as it always was.
 */
class PaymentPlanner
{
    /**
     * @param  array{enrollment_intent_id?: ?string, course_id: string, discount_code?: ?string}  $validated
     */
    public function plan(array $validated, string $paymentType, ?User $authUser, int|string|null $payerId, ?string $origin): PaymentPlan|PaymentRefusal
    {
        $locked = $payerId !== null ? StudentPaymentLock::acquire($payerId) : null;

        $parties = $this->parties($validated, $authUser, $locked);
        if ($parties instanceof PaymentRefusal) {
            return $parties;
        }
        [$intent, $user] = $parties;

        if ($refusal = $this->checkAccount($user)) {
            return $refusal;
        }

        // Shared lock on the platform currency, last in the order student, intent, currency, held to
        // the end of this transaction: a platform currency change waits for the payment being
        // recorded here, and a payment waits for a change in progress. See PlatformCurrencyLock.
        $platformCurrencyRow = PlatformCurrencyLock::shared();

        if (! $intent && ($refusal = $this->checkPortalStudent($user, (string) $validated['course_id'], $paymentType))) {
            return $refusal;
        }

        // Backend resolves the active gateway from admin settings, then server configuration.
        $gatewayName = strtolower(trim(GatewaySettings::activeGateway()));
        $frontendUrl = FrontendUrl::resolve($origin);

        if ($refusal = $this->checkConfiguration($gatewayName, $frontendUrl)) {
            return $refusal;
        }

        if ($intent && ($refusal = $this->checkIntent($intent, $user))) {
            return $refusal;
        }

        $terms = $this->courseTerms($validated['course_id'], $user, $platformCurrencyRow);
        if ($terms instanceof PaymentRefusal) {
            return $terms;
        }
        ['course' => $course, 'currency' => $currency, 'agreed_total' => $agreedTotal, 'enrolment' => $enrolment] = $terms;

        // A discount code takes effect only on a full payment for an enrolment that does not exist yet,
        // and it is worked out here, under the code's lock, never taken from the request.
        $discount = null;
        if (! empty($validated['discount_code'])) {
            $applied = $this->applyDiscount((string) $validated['discount_code'], $paymentType, $user, $course, $enrolment, $agreedTotal, $currency);
            if ($applied instanceof PaymentRefusal) {
                return $applied;
            }
            $discount = $applied;
            $agreedTotal = $discount->finalMinor / 100;
        }

        $amount = $this->amountToCharge($paymentType, $enrolment, $agreedTotal);
        if ($discount && $discount->finalMinor <= 0) {
            return PaymentRefusal::of(422, ['message' => 'This code covers the whole price. Enrol without paying.', 'code' => DiscountRefusal::COVERS_TOTAL]);
        }
        if ($amount <= 0) {
            return PaymentRefusal::of(422, ['message' => 'There is no payable amount for this enrollment.']);
        }

        return new PaymentPlan(
            user: $user,
            intent: $intent,
            course: $course,
            amount: $amount,
            amountMinor: (int) round($amount * 100),
            agreedTotalMinor: (int) round($agreedTotal * 100),
            currency: $currency,
            gateway: $gatewayName,
            frontendUrl: (string) $frontendUrl,
            discount: $discount,
        );
    }

    private function applyDiscount(string $codeText, string $paymentType, User $user, Course $course, ?object $enrolment, float $agreedTotal, string $currency): DiscountApplication|PaymentRefusal
    {
        if ($paymentType !== 'full') {
            return PaymentRefusal::of(422, ['message' => 'A discount code can only be used when paying the full amount.', 'code' => DiscountRefusal::FULL_PAYMENT_ONLY]);
        }
        if ($enrolment) {
            return PaymentRefusal::of(422, ['message' => 'A discount code can only be used when you first enrol in a course.', 'code' => DiscountRefusal::NOT_APPLICABLE]);
        }

        $result = app(DiscountPricing::class)->evaluate($codeText, $user, $course, (int) round($agreedTotal * 100), $currency, lock: true);

        return $result instanceof DiscountRefusal ? PaymentRefusal::of(422, $result->body()) : $result;
    }

    /**
     * Who is paying: the intent's owner or the signed-in student. Locks the enrolment intent.
     *
     * @return array{0: ?EnrollmentIntent, 1: User}|PaymentRefusal
     */
    private function parties(array $validated, ?User $authUser, ?User $locked): array|PaymentRefusal
    {
        if (empty($validated['enrollment_intent_id'])) {
            if (! $authUser || ! $locked) {
                return PaymentRefusal::of(401, ['message' => 'Unauthorized']);
            }

            return [null, $locked];
        }

        /** @var EnrollmentIntent $intent */
        $intent = EnrollmentIntent::query()
            ->where('id', (string) $validated['enrollment_intent_id'])
            ->lockForUpdate()
            ->firstOrFail();

        // A signed-in caller may only act on their own enrollment.
        if ($authUser && (int) $authUser->id !== (int) $intent->user_id) {
            return PaymentRefusal::accountMismatch();
        }

        /** @var User $user */
        $user = $locked ?? User::query()->findOrFail($intent->user_id);

        return [$intent, $user];
    }

    private function checkAccount(User $user): ?PaymentRefusal
    {
        if (! $user->isStudent()) {
            return PaymentRefusal::of(403, ['message' => 'Only student accounts can make enrollment payments.']);
        }

        if ($user->isAccountRestricted()) {
            return PaymentRefusal::of(403, [
                'message' => 'This account is restricted. Please contact an administrator.',
                'code' => 'ACCOUNT_RESTRICTED',
            ]);
        }

        return null;
    }

    /** Without an intent this is the signed-in portal flow, for activated students only. */
    private function checkPortalStudent(User $user, string $courseId, string $paymentType): ?PaymentRefusal
    {
        if ((string) ($user->status ?? 'active') !== 'active' || ! $user->has_active_enrollment) {
            return PaymentRefusal::of(403, [
                'message' => 'Continue your enrollment to access this page.',
                'next_step' => 'select-course',
            ]);
        }

        $enrolled = DB::table('enrollments')
            ->where('student_id', $user->id)
            ->where('course_id', $courseId)
            ->exists();

        if ($enrolled && $paymentType === 'enrollment_fee') {
            return PaymentRefusal::of(422, [
                'message' => 'You are already enrolled in this course. Pay the outstanding balance instead.',
                'code' => 'ALREADY_ENROLLED',
            ]);
        }

        return null;
    }

    /**
     * Checked before any record is changed, so a misconfigured server leaves earlier pending
     * payments as they were.
     */
    private function checkConfiguration(string $gatewayName, ?string $frontendUrl): ?PaymentRefusal
    {
        $configurationError = match (true) {
            $gatewayName === 'bulkclix' => [501, 'Bulkclix payment initialization is not configured on the server.'],
            $gatewayName !== 'paystack' => [502, 'Unsupported payment gateway.'],
            GatewaySettings::paystackSecretKey() === '' => [502, 'Paystack is not configured.'],
            $frontendUrl === null => [500, 'FRONTEND_URL is not configured.'],
            default => null,
        };

        if (! $configurationError) {
            return null;
        }

        [$status, $message] = $configurationError;
        Log::error('Payment could not start because of server configuration.', ['reason' => $message]);

        return PaymentRefusal::of($status, ['message' => $message]);
    }

    /**
     * Onboarding initiation (intent-based) rules: students without an active enrollment must be
     * able to select a course and pay, and the intent must be in a resumable state.
     */
    private function checkIntent(EnrollmentIntent $intent, User $user): ?PaymentRefusal
    {
        $status = (string) ($user->status ?? 'active');
        $hasActiveEnrollment = (bool) ($user->has_active_enrollment ?? false);

        if ($status !== 'pending' && $hasActiveEnrollment) {
            return PaymentRefusal::of(422, ['message' => 'User is already active and enrolled.']);
        }

        // If the account is incomplete but not explicitly marked pending (legacy/seeded data),
        // normalize it to pending so downstream logic is consistent.
        if ($status !== 'pending' && ! $hasActiveEnrollment) {
            $user->status = 'pending';
            $user->save();
        }

        if (! in_array((string) $intent->state, ['awaiting_course', 'awaiting_payment'], true)) {
            return PaymentRefusal::of(422, ['message' => 'Enrollment intent is not available for payment.']);
        }

        return null;
    }

    /**
     * The course, the currency and the total this payment is started against.
     *
     * Shared lock on the course, last in the order student, intent, currency, course, held to the
     * end of this transaction: an edit of the course's price or currency waits for the payment
     * recorded here, and this payment waits for an edit in progress and then reads what it wrote.
     * See CourseLock. The provider is not called while it is held (see PaymentInitiation).
     *
     * @return array{course: Course, currency: string, agreed_total: float, enrolment: ?object}|PaymentRefusal
     */
    private function courseTerms(string $courseId, User $user, mixed $platformCurrencyRow): array|PaymentRefusal
    {
        /** @var Course $course */
        $course = CourseLock::shared($courseId);
        $isPublished = (bool) ($course->published ?? false);
        if (! $isPublished && $course->status !== 'published') {
            return PaymentRefusal::of(422, ['message' => 'Course is not available for enrollment.']);
        }

        // A course marked free is enrolled in without paying. An enrolment that already exists keeps its
        // own agreed total, so only a student with none yet is turned away from the payment.
        if ($course->is_free && ! DB::table('enrollments')->where('student_id', $user->id)->where('course_id', (string) $course->id)->exists()) {
            return PaymentRefusal::of(422, [
                'message' => 'This course is free. Enrol without paying.',
                'code' => 'COURSE_IS_FREE',
            ]);
        }

        // A withdrawn enrolment is closed. Nothing new is charged against it, whatever the payment
        // type; an administrator must reinstate it first.
        $enrolment = DB::table('enrollments')
            ->where('student_id', $user->id)
            ->where('course_id', (string) $course->id)
            ->first();
        if (EnrollmentStatus::isWithdrawn($enrolment)) {
            return PaymentRefusal::of(422, [
                'message' => 'Your enrolment in this course has ended. Please contact an administrator.',
                'code' => 'ENROLLMENT_WITHDRAWN',
            ]);
        }

        // Read under the lock above, not from the cache: the cache is flushed only after a currency
        // change commits, so it can still hold the old currency when the lock is released.
        $defaultCurrency = PlatformCurrencyLock::inForce($platformCurrencyRow)
            ?? throw new RuntimeException('Platform currency is not configured. Set PLATFORM_CURRENCY or update platform settings.');
        $currency = Currency::normalize((string) ($course->currency ?: $defaultCurrency)) ?: $defaultCurrency;

        // The total this payment is started against: what the enrolment agreed, which no price edit
        // changes, or, with no enrolment yet, the course price now. Recorded on the payment.
        $agreedTotal = $enrolment ? (float) $enrolment->total_price : (float) $course->price;

        // An enrolment with no recorded price (legacy data) is left as it is until someone has looked
        // at it: nothing is charged against it, because it cannot be said what that would pay for.
        if ($enrolment && $agreedTotal <= 0 && ((float) $course->price > 0 || (float) ($enrolment->balance_due ?? 0) > 0)) {
            return PaymentRefusal::of(422, [
                'message' => 'The price of your enrolment needs to be checked before you can pay. Please contact an administrator.',
                'code' => 'ENROLLMENT_PRICE_UNDER_REVIEW',
            ]);
        }

        return ['course' => $course, 'currency' => $currency, 'agreed_total' => $agreedTotal, 'enrolment' => $enrolment];
    }

    /** What to charge (backend-authoritative), never below zero. */
    private function amountToCharge(string $paymentType, ?object $enrolment, float $agreedTotal): float
    {
        if ($paymentType === 'enrollment_fee') {
            $amount = min($this->enrollmentFee(), $agreedTotal);
        } else {
            // "balance" needs an enrollment. "full" pays the remaining balance if there is one,
            // otherwise the total price.
            $amount = $enrolment
                ? (float) ($enrolment->balance_due ?? 0)
                : ($paymentType === 'full' ? $agreedTotal : 0.0);
        }

        return max(0.0, (float) $amount);
    }

    private function enrollmentFee(): float
    {
        return max(0.0, (float) Setting::getValue('enrollment_fee', '0'));
    }
}
