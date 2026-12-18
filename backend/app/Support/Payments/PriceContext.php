<?php

namespace App\Support\Payments;

use App\Models\Course;
use App\Models\Payment;
use App\Models\PaymentReview;
use App\Models\User;
use App\Support\AuditTrail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The price a payment was started against, and what happens when it cannot be applied as it stands.
 *
 * The pricing policy (docs/implementation/PHASE_3_COURSE_PRICING_POLICY_DECISION.md):
 *  - an enrolment's total is agreed when it is created and no later price edit changes it;
 *  - a payment keeps the total it was started against (payments.agreed_total_minor), so a
 *    confirmation that creates the enrolment prices it with that, not with the course today;
 *  - where the two cannot both hold, nothing is repriced: the payment is flagged for an
 *    administrator. Changing an agreed total needs a separate, audited process, which does not
 *    exist yet.
 */
final class PriceContext
{
    public const COLUMN = 'agreed_total_minor';

    /** Start of the note on each kind of flag, by which a repeat settlement recognises its own. */
    public const DIFFERS = 'Started at a different price.';

    public const NO_PRICE_ON_ENROLLMENT = 'Received on an enrolment with no recorded price.';

    public const NOT_RECORDED = 'No price was recorded when this payment was started.';

    /** Payments now add up to more than the enrolment's agreed total (#44). */
    public const OVERPAID = 'Paid more than the agreed total.';

    /** A discount code's use was honoured after its reservation lapsed and the limit was reached. */
    public const DISCOUNT_HONOURED_LATE = 'Discount honoured after its reservation lapsed.';

    /**
     * False until the migration has run, so payments work on either side of it. Not cached: it is
     * asked once per payment started, and a stale answer would silently drop the price.
     */
    public static function supported(): bool
    {
        return Schema::hasColumn('payments', self::COLUMN);
    }

    /** What the payment recorded, in minor units, or null for a payment made without it. */
    public static function recordedMinor(Payment $payment): ?int
    {
        $value = $payment->getAttribute(self::COLUMN);

        return $value === null ? null : (int) $value;
    }

    /**
     * The total of an enrolment that this confirmed payment creates, in major units.
     *
     * A payment made before the total was recorded:
     *  - "full": it was for the whole price (it can only create an enrolment where none existed
     *    when it was started), so its amount is that price. The caller flags it when that is not
     *    the course price now;
     *  - anything else: the price it was started against is not stored anywhere. The course price
     *    at confirmation is used, and the second value returned tells the caller to say so.
     *
     * @return array{0: float, 1: bool} the total, and whether it had to be taken from the course
     */
    public static function totalForNewEnrollment(Payment $payment, Course $course): array
    {
        $recorded = self::recordedMinor($payment);
        if ($recorded !== null) {
            return [$recorded / 100, false];
        }

        if ((string) $payment->payment_type === 'full') {
            return [$payment->amountMinor() / 100, false];
        }

        return [(float) $course->price, true];
    }

    /**
     * Leaves a flagged review and an audit entry, once per payment and kind. Call inside the
     * settlement transaction, after the student's lock: settlement repeats for payments that are
     * already successful.
     *
     * @param  array<string, mixed>  $facts  what an administrator needs to decide, in minor units
     */
    public static function flag(Payment $payment, string $kind, string $explanation, array $facts, User $student): void
    {
        // Without the review table there is nothing to de-duplicate against; the log still says it.
        if (! Schema::hasTable('payment_reviews')) {
            Log::warning($kind . ' ' . $explanation, ['payment_id' => (string) $payment->getKey()] + $facts);

            return;
        }

        $flagged = PaymentReview::query()
            ->where('payment_id', $payment->getKey())
            ->where('decision', PaymentReview::FLAGGED)
            ->where('note', 'like', $kind . '%')
            ->exists();
        if ($flagged) {
            return;
        }

        PaymentReview::query()->create([
            'payment_id' => $payment->getKey(),
            'reviewer_id' => null,
            'decision' => PaymentReview::FLAGGED,
            'note' => $kind . ' ' . $explanation,
        ]);

        AuditTrail::log(
            'payment.price_review_required',
            null,
            'payment',
            (string) $payment->getKey(),
            after: $facts + ['currency' => $payment->currency, 'amount_minor' => $payment->amountMinor()],
            context: ['kind' => $kind],
            subject: $student,
        );
    }
}
