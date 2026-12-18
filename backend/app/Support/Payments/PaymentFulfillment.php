<?php

namespace App\Support\Payments;

use App\Mail\EnrollmentConfirmed;
use App\Models\Course;
use App\Models\EnrollmentIntent;
use App\Models\Payment;
use App\Models\User;
use App\Services\Admin\InstallmentPlans;
use App\Services\EnrollmentAccessService;
use App\Services\Discounts\DiscountReservations;
use App\Services\InstallmentOverdue;
use App\Services\PaymentReminders;
use App\Services\Payments\PaymentAllocator;
use App\Services\RestrictionRelease;
use App\Support\EnrollmentStatus;
use App\Support\InstructorAlerts;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * What a confirmed payment buys: the enrolment, the student's activation and the confirmation
 * email. Safe to repeat. Reached only through PaymentSettlement, whichever way the confirmation
 * arrived.
 */
class PaymentFulfillment
{
    public static function fulfill(Payment $payment, string $reference, User $user, Course $course): void
    {
        [$enrollmentId, $withdrawn, $before] = DB::transaction(function () use ($payment, $user, $course, $reference) {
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

            // Whether this payment is what lifts an overdue balance (#48): read before it is applied.
            $before = [
                'overdue' => $existing !== null && ! $withdrawn && EnrollmentAccessService::isOverdue($existing),
                'balance_due' => (float) ($existing->balance_due ?? 0),
            ];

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

                // The use of a discount code this payment held is redeemed with the enrolment it paid for.
                $discounted = app(DiscountReservations::class)->redeemForPayment($payment, $student, $enrollmentId) !== null;

                // From the course's active plan, for the total this enrolment was agreed at. A discounted
                // total is smaller than the plan's, so the plan's installments are scaled down to it.
                app(InstallmentPlans::class)->generateForNewEnrollment($enrollmentId, $course, (int) round($totalPrice * 100), $student, scaleToTotal: $discounted);

                InstructorAlerts::studentEnrolled($course, $student);
            } else {
                // The enrolment already existed, so the discounted price was not used for it: the use is given back.
                app(DiscountReservations::class)->releaseForPayments([$payment->id]);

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

            // Money above the agreed total is kept as the enrolment's credit, never dropped silently:
            // the balance shows it and an administrator decides whether to refund it (#44).
            $creditMinor = (int) round($totalPaid * 100) - (int) round($totalPrice * 100);
            if (! $unpriced && $totalPrice > 0 && $creditMinor > 0) {
                PriceContext::flag($payment, PriceContext::OVERPAID,
                    "Successful payments for this enrolment now exceed its agreed total by {$creditMinor} (minor units). The balance is 0 and the difference is shown as credit. Refund it in the provider and record the refund, or leave it as credit.",
                    ['enrollment_id' => $enrollmentId, 'credit_minor' => $creditMinor], $student);
            }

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

            return [$enrollmentId, $withdrawn, $before];
        });

        // The stored record of which installment this payment paid (#44). Safe to repeat; a failure is
        // reported and the next confirmation, refund or `payments:sync-allocations` run catches up.
        DB::afterCommit(fn () => rescue(fn () => app(PaymentAllocator::class)->sync($enrollmentId)));

        // A reminder about what has now been paid comes down at once (#49). A failure here is
        // reported and left for the daily run: it must never affect the payment.
        DB::afterCommit(fn () => rescue(fn () => app(PaymentReminders::class)->retireSettled($enrollmentId)));

        // The same for the stored installment state (#46): what has just been paid is no longer overdue.
        DB::afterCommit(fn () => rescue(fn () => app(InstallmentOverdue::class)->sync($enrollmentId)));

        // Access comes back as soon as the payment is confirmed, not on the next scheduled run, and
        // the release is recorded with this payment as its trigger (#48). The same rule for the
        // payment itself: a failure is reported and the scheduled check releases it instead.
        DB::afterCommit(fn () => rescue(fn () => app(RestrictionRelease::class)->afterPayment($enrollmentId, $payment, $before)));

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

    public static function queueConfirmationOnce(User $user, Course $course, string $enrollmentId): void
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
