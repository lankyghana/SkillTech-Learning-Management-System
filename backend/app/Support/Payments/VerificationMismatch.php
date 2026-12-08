<?php

namespace App\Support\Payments;

use App\Models\Payment;
use App\Models\PaymentReview;
use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Support\AuditTrail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The provider's confirmed amount or currency differs from what the payment was started for.
 *
 * Nothing about the payment's expected amount or currency, or the enrolment's agreed total, is
 * changed here. What happens to the payment is decided by PaymentSettlement:
 *  - less than expected, or another currency: not confirmed, nothing credited;
 *  - more than expected: confirmed for the expected amount only. The difference is not credited.
 *
 * Each case leaves an audit entry and a flagged review, once per payment and per set of values the
 * provider reported, so repeated callbacks and webhooks add nothing. The audit entry holds the
 * figures and is what the reconciliation report reads, so the case stays listed whatever is
 * decided about it later.
 */
final class VerificationMismatch
{
    public const EVENT = 'payment.verification_mismatch';

    public const BELOW_EXPECTED = 'amount_below_expected';

    public const ABOVE_EXPECTED = 'amount_above_expected';

    public const CURRENCY_DIFFERS = 'currency_differs';

    private const NOTES = [
        self::BELOW_EXPECTED => 'Provider amount is below the expected amount. The payment was not confirmed and nothing was credited.',
        self::ABOVE_EXPECTED => 'Provider amount is above the expected amount. The payment was confirmed for the expected amount only; decide what happens to the difference.',
        self::CURRENCY_DIFFERS => 'Provider currency differs from the expected currency. The payment was not confirmed and nothing was converted or credited.',
    ];

    /**
     * Call inside the settlement transaction, after the student's lock was taken: that is what
     * keeps two deliveries arriving together from both recording it.
     */
    public static function record(Payment $payment, string $kind, int $providerMinor, ?string $providerCurrency): void
    {
        $providerCurrency = $providerCurrency === null ? null : mb_substr(strtoupper($providerCurrency), 0, 8);
        $facts = [
            'payment_id' => (string) $payment->getKey(),
            'kind' => $kind,
            'expected_amount_minor' => $payment->amountMinor(),
            'expected_currency' => $payment->currency,
            'provider_amount_minor' => $providerMinor,
            'provider_currency' => $providerCurrency,
        ];

        $known = self::entries($payment->student_id)->contains(
            fn (array $entry) => $entry['payment_id'] === $facts['payment_id']
                && $entry['kind'] === $kind
                && $entry['provider_amount_minor'] === $providerMinor
                && $entry['provider_currency'] === $providerCurrency
        );
        if ($known) {
            return;
        }

        $figures = sprintf(
            'Expected %s, the provider reported %s.',
            self::money($facts['expected_amount_minor'], $facts['expected_currency']),
            self::money($providerMinor, $providerCurrency),
        );

        // Before the payment_reviews migration has run, the audit entry and the log still say it.
        if (Schema::hasTable('payment_reviews')) {
            PaymentReview::query()->create([
                'payment_id' => $payment->getKey(),
                'reviewer_id' => null,
                'decision' => PaymentReview::FLAGGED,
                'note' => self::NOTES[$kind] . ' ' . $figures,
            ]);
        }

        AuditTrail::log(
            self::EVENT,
            null,
            'payment',
            (string) $payment->getKey(),
            after: $facts,
            subject: User::query()->find($payment->student_id),
        );

        Log::warning('Payment verification mismatch.', $facts);
    }

    /**
     * Every mismatch on record, newest first, for one student or for everyone.
     *
     * @return Collection<int, array{payment_id: string, kind: string, expected_amount_minor: int, expected_currency: ?string, provider_amount_minor: int, provider_currency: ?string, recorded_at: ?string}>
     */
    public static function entries(int|string|null $studentId = null): Collection
    {
        return SecurityAuditLog::query()
            ->where('event', self::EVENT)
            ->when($studentId !== null, fn ($query) => $query->where('subject_id', $studentId))
            ->orderByDesc('id')
            ->get(['context', 'created_at'])
            ->map(function (SecurityAuditLog $log) {
                $facts = $log->context['after'] ?? [];

                return [
                    'payment_id' => (string) ($facts['payment_id'] ?? ''),
                    'kind' => (string) ($facts['kind'] ?? ''),
                    'expected_amount_minor' => (int) ($facts['expected_amount_minor'] ?? 0),
                    'expected_currency' => $facts['expected_currency'] ?? null,
                    'provider_amount_minor' => (int) ($facts['provider_amount_minor'] ?? 0),
                    'provider_currency' => $facts['provider_currency'] ?? null,
                    'recorded_at' => $log->created_at?->toIso8601String(),
                ];
            });
    }

    private static function money(int $minor, ?string $currency): string
    {
        return number_format($minor / 100, 2, '.', '') . ' ' . ($currency ?? '(no currency)');
    }
}
