<?php

namespace App\Support\Payments;

use App\Models\Course;
use App\Models\Payment;
use App\Models\PaymentReview;
use App\Models\User;
use App\Support\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * A payment that settled after the student's enrolment was withdrawn.
 *
 * The money is real, so settlement still records it. It must not pass unnoticed, though: the
 * student is not told they are enrolled and gets no access, so without a signal nobody would
 * ever look at it. Settlement therefore leaves an audit entry and a flagged payment review, once
 * per payment, and the reconciliation report lists these payments. Deciding what to do (refund
 * outside this system, or reinstate the enrolment) stays with an administrator.
 */
final class WithdrawnEnrollmentPayment
{
    /** Start of the note on the flag. The reconciliation report recognises the flag by it. */
    public const NOTE = 'Received on a withdrawn enrolment.';

    /**
     * Call inside the settlement transaction, after the student's lock was taken. Safe to call
     * again for the same payment: settlement repeats for payments that are already successful.
     */
    public static function flag(Payment $payment, string $enrollmentId, User $student, Course $course): void
    {
        $alreadyFlagged = Schema::hasTable('payment_reviews')
            && self::flagged()->where('payments.id', $payment->getKey())->exists();
        if ($alreadyFlagged) {
            return;
        }

        if (Schema::hasTable('payment_reviews')) {
            PaymentReview::query()->create([
                'payment_id' => $payment->getKey(),
                'reviewer_id' => null,
                'decision' => PaymentReview::FLAGGED,
                'note' => self::NOTE . ' The payment was recorded, the enrolment stays withdrawn and the student was not notified. Refund it or reinstate the enrolment.',
            ]);
        }

        AuditTrail::log(
            'payment.received_on_withdrawn_enrollment',
            null,
            'payment',
            (string) $payment->getKey(),
            after: [
                'enrollment_id' => $enrollmentId,
                'course_id' => (string) $course->getKey(),
                'amount_minor' => $payment->amountMinor(),
                'currency' => $payment->currency,
            ],
            subject: $student,
        );
    }

    /** Payments carrying the flag, whatever was decided about them since. */
    public static function flagged(): Builder
    {
        return Payment::query()->whereIn('payments.id', PaymentReview::query()
            ->where('decision', PaymentReview::FLAGGED)
            ->where('note', 'like', self::NOTE . '%')
            ->select('payment_id'));
    }
}
