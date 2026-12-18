<?php

namespace App\Services\Payments;

use App\Models\EnrollmentIntent;
use App\Models\Payment;
use App\Models\User;
use App\Services\Discounts\DiscountReservations;
use App\Support\Payments\PlatformCurrencyLock;
use Illuminate\Support\Facades\DB;

/**
 * Starting a payment (#99), in three steps:
 *
 *  1. Check the request and work out the amount (a transaction, {@see PaymentPlanner}).
 *  2. Open the checkout. No row is locked while the provider is asked, so confirmations and account
 *     changes are not held up by it ({@see CheckoutOpener}).
 *  3. Record it, unless what was priced has changed in the meantime (a transaction that plans
 *     again). A checkout that is not recorded is never shown to the payer.
 *
 * Each step that can be refused returns a {@see PaymentRefusal}.
 */
class PaymentInitiation
{
    public function __construct(
        private readonly PaymentPlanner $planner,
        private readonly CheckoutOpener $checkout,
    ) {}

    /**
     * @param  array{enrollment_intent_id?: ?string, course_id: string, payment_type?: ?string}  $validated
     * @param  ?string  $origin  the request's Origin header, where the payer is sent back to
     * @return PaymentRefusal|array{authorization_url: string, payment_url: string}
     */
    public function start(array $validated, ?User $authUser, ?string $origin): PaymentRefusal|array
    {
        $paymentType = (string) ($validated['payment_type'] ?? 'enrollment_fee');

        // Whose payments this concerns. Read before the transactions, each of which must lock
        // that student before it reads anything else.
        $payerId = ! empty($validated['enrollment_intent_id'])
            ? EnrollmentIntent::query()->whereKey((string) $validated['enrollment_intent_id'])->value('user_id')
            : $authUser?->id;

        // The platform currency's lock row has to exist before any transaction takes the lock.
        PlatformCurrencyLock::ensureRow();

        $plan = fn () => $this->planner->plan($validated, $paymentType, $authUser, $payerId, $origin);

        $planned = DB::transaction($plan, 3);
        if ($planned instanceof PaymentRefusal) {
            return $planned;
        }

        $payment = $this->checkout->open($planned, $paymentType);
        if ($payment instanceof PaymentRefusal) {
            return $payment;
        }

        return DB::transaction(fn () => $this->record($plan, $planned, $payment), 3);
    }

    /** Step 3. Planned again here, inside the transaction that saves the payment. */
    private function record(callable $plan, PaymentPlan $planned, Payment $payment): PaymentRefusal|array
    {
        $current = $plan();
        if ($current instanceof PaymentRefusal) {
            return $current;
        }

        if ($current->terms() !== $planned->terms()) {
            return PaymentRefusal::of(409, [
                'message' => 'Your balance changed while the payment was starting. Please try again.',
                'code' => 'BALANCE_CHANGED',
            ]);
        }

        $this->replacePendingPayments($current);

        // A copy, so that a repeated attempt after a deadlock starts from an unsaved record.
        $record = clone $payment;
        $record->save();

        // The use of the discount code this payment is for is held until it is confirmed, fails or lapses.
        if ($current->discount) {
            app(DiscountReservations::class)->reserve($current->discount, $current->user, $current->course, $record);
        }

        // Persist selected course + payment linkage for resume-safe onboarding.
        if ($intent = $current->intent) {
            $intent->state = 'awaiting_payment';
            $intent->course_id = (string) $record->course_id;
            $intent->payment_id = (string) $record->id;
            $intent->reference = (string) $record->reference;
            $intent->save();
        }

        return [
            'authorization_url' => $record->payment_url,
            'payment_url' => $record->payment_url,
        ];
    }

    /**
     * Always start a new payment: earlier pending ones are marked failed, so the wrong amount is
     * not paid by accident (a later confirmation from the provider is still honoured). Call only
     * after planning, in the same transaction.
     */
    private function replacePendingPayments(PaymentPlan $plan): void
    {
        $intent = $plan->intent;

        $earlier = Payment::query()->where('status', 'pending');

        if ($intent) {
            // Onboarding: the payment this intent points at.
            $earlier->whereKey((string) $intent->payment_id);
        } else {
            // Signed-in: every pending payment of this student for this course.
            $earlier->where('student_id', $plan->user->id)->where('course_id', $plan->course->id);
        }

        // Found by an ordinary read and updated by primary key: see StudentPaymentLock.
        $ids = $earlier->pluck('id');
        if ($ids->isNotEmpty()) {
            Payment::query()->whereKey($ids->all())->where('status', 'pending')->update(['status' => 'failed']);
            app(DiscountReservations::class)->releaseForPayments($ids);
        }
    }
}
