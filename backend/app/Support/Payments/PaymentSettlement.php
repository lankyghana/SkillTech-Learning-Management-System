<?php

namespace App\Support\Payments;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Confirms a payment with its provider and applies the outcome. Shared by the browser
 * verification endpoint, the webhook and an administrator's re-verification, so all follow the
 * same rules.
 */
class PaymentSettlement
{
    public const SUCCESSFUL = 'successful';

    public const PENDING = 'pending';

    public const FAILED = 'failed';

    public const AMOUNT_MISMATCH = 'amount_mismatch';

    public const CURRENCY_MISMATCH = 'currency_mismatch';

    /** Provider statuses that mean the transaction will not succeed. */
    private const FINAL_FAILURES = ['failed', 'reversed'];

    /** The payment a provider reference belongs to, whether it came from a browser or a webhook. */
    public static function findByReference(string $reference): ?Payment
    {
        return Payment::query()
            ->where('reference', $reference)
            ->orWhere('paystack_reference', $reference)
            ->first();
    }

    /**
     * @return string one of the constants above
     *
     * @throws GatewayUnavailableException the provider could not be asked; nothing changed
     * @throws RuntimeException the gateway is unsupported or not configured
     */
    public static function settle(Payment $payment, string $reference): string
    {
        $gateway = $payment->gateway ?: $payment->payment_method ?: 'paystack';

        // Ask the provider before opening the transaction so no lock is held during the HTTP call.
        $result = $payment->status === self::SUCCESSFUL
            ? null
            : GatewayManager::resolve($gateway)->verify($reference);

        // Do not call this inside a transaction that has already read something: the totals
        // below would then miss payments confirmed in the meantime (see StudentPaymentLock).
        // Repeated if the database reports a deadlock; nothing outside it is changed.
        return DB::transaction(function () use ($payment, $reference, $gateway, $result) {
            // First statement, so that later reads include every payment confirmed before this one.
            StudentPaymentLock::acquire($payment->student_id);

            // Shared, second, as everywhere (student, ..., course, then payment rows): a new enrolment
            // takes the course price as it is here, so an edit of that price waits for this
            // transaction. A payment's course never changes, so it is known before the payment is
            // locked. Not held during the provider call above. See CourseLock.
            $course = CourseLock::sharedOrNull($payment->course_id);

            /** @var Payment $locked */
            $locked = Payment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            // A payment already confirmed (possibly by a concurrent request) is never downgraded.
            if ($locked->status !== self::SUCCESSFUL) {
                $outcome = self::outcome($locked, $result ?? []);
                if ($outcome === self::PENDING) {
                    return $outcome;
                }

                // Recorded in the same transaction as the status it explains. A payment already
                // confirmed never reaches this point, so nothing about it can change.
                self::recordMismatch($locked, $outcome, $result ?? []);

                $locked->status = $outcome === self::SUCCESSFUL ? self::SUCCESSFUL : self::FAILED;
                // When the provider's confirmation was applied. Only this server-side path writes it.
                if ($outcome === self::SUCCESSFUL && self::recordsVerifiedAt() && $locked->verified_at === null) {
                    $locked->verified_at = now();
                }
                if ($gateway === 'paystack' && is_array($result['raw'] ?? null)) {
                    $locked->paystack_response = $result['raw'];
                }
                $locked->save();

                if ($outcome !== self::SUCCESSFUL) {
                    app(\App\Services\Discounts\DiscountReservations::class)->releaseForPayments([$locked->getKey()]);

                    return $outcome;
                }
            }

            // Same transaction as the status change: if fulfilment fails, the payment stays retryable.
            $user = User::query()->find($locked->student_id);
            if ($user && $course) {
                PaymentFulfillment::fulfill($locked, $reference, $user, $course);
            }

            return self::SUCCESSFUL;
        }, 3);
    }

    /** False until the verified_at migration has run, so settlement works on either side of it. */
    public static function recordsVerifiedAt(): bool
    {
        static $supported = null;

        return $supported ??= Schema::hasColumn('payments', 'verified_at');
    }

    private static function outcome(Payment $payment, array $result): string
    {
        $status = (string) ($result['status'] ?? 'unknown');

        if (in_array($status, self::FINAL_FAILURES, true)) {
            return self::FAILED;
        }

        if ($status !== 'success') {
            // abandoned, ongoing, pending, processing, queued or unrecognised: may still complete.
            return self::PENDING;
        }

        // Currency first: amounts in different currencies cannot be compared.
        $paidCurrency = $result['currency'] ?? null;
        if (is_string($paidCurrency) && $payment->currency && strtoupper($paidCurrency) !== strtoupper((string) $payment->currency)) {
            return self::CURRENCY_MISMATCH;
        }

        if ((int) ($result['amount_minor'] ?? 0) < $payment->amountMinor()) {
            return self::AMOUNT_MISMATCH;
        }

        return self::SUCCESSFUL;
    }

    /** An overpayment is still confirmed (the amount owed was paid) but never passes unnoticed. */
    private static function recordMismatch(Payment $payment, string $outcome, array $result): void
    {
        $providerMinor = (int) ($result['amount_minor'] ?? 0);

        $kind = match (true) {
            $outcome === self::CURRENCY_MISMATCH => VerificationMismatch::CURRENCY_DIFFERS,
            $outcome === self::AMOUNT_MISMATCH => VerificationMismatch::BELOW_EXPECTED,
            $outcome === self::SUCCESSFUL && $providerMinor > $payment->amountMinor() => VerificationMismatch::ABOVE_EXPECTED,
            default => null,
        };

        if ($kind !== null) {
            $currency = $result['currency'] ?? null;
            VerificationMismatch::record($payment, $kind, $providerMinor, is_string($currency) ? $currency : null);
        }
    }
}
