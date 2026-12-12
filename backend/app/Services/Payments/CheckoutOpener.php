<?php

namespace App\Services\Payments;

use App\Models\Payment;
use App\Support\Payments\GatewayManager;
use App\Support\Payments\PriceContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Asks the payment provider for a checkout page (#99).
 *
 * The provider is reached through the gateway strategy, {@see GatewayManager::resolve()}, so a new
 * provider needs no change here. No transaction is open and no row is locked while the provider is
 * asked, so confirmations and account changes are not held up by it.
 */
class CheckoutOpener
{
    /** Returns the payment to record, not yet saved. */
    public function open(PaymentPlan $plan, string $paymentType): PaymentRefusal|Payment
    {
        $reference = (string) Str::uuid();
        $gatewayName = $plan->gateway;

        $payment = $this->newPayment($plan, $paymentType, $reference);

        // Protect verify(): include a server-generated state token in the callback URL.
        $state = $this->issueVerifyState($payment);

        try {
            $result = GatewayManager::resolve($gatewayName)->initialize([
                'email' => $plan->user->email,
                'amount' => $plan->amountMinor,
                'currency' => $plan->currency,
                'reference' => $reference,
                'callback_url' => $this->appendQuery($plan->frontendUrl . '/enrollment-success', ['state' => $state]),
                'metadata' => $this->metadata($plan),
            ]);
        } catch (ConnectionException) {
            return PaymentRefusal::of(502, ['message' => 'Unable to reach the payment provider.']);
        } catch (RuntimeException $e) {
            return PaymentRefusal::of($gatewayName === 'bulkclix' ? 501 : 502, ['message' => $e->getMessage()]);
        }

        $paymentUrl = $result['authorization_url'] ?? null;
        if (! $paymentUrl) {
            return PaymentRefusal::of(502, ['message' => 'Payment URL was not generated.']);
        }

        if ($gatewayName === 'paystack' && array_key_exists('raw', $result)) {
            $payment->paystack_response = is_array($result['raw']) ? $result['raw'] : null;
        }
        $payment->payment_url = $paymentUrl;

        return $payment;
    }

    private function newPayment(PaymentPlan $plan, string $paymentType, string $reference): Payment
    {
        $payment = new Payment;
        $payment->id = (string) Str::uuid();
        $payment->student_id = $plan->user->id;
        $payment->course_id = $plan->course->id;
        $payment->amount = $plan->amount;
        $payment->amount_minor = $plan->amountMinor;
        $payment->currency = $plan->currency;
        $payment->status = 'pending';
        $payment->payment_method = $plan->gateway;
        $payment->paystack_reference = $reference;
        $payment->reference = $reference;
        $payment->gateway = $plan->gateway;
        $payment->payment_type = $paymentType;
        if (PriceContext::supported()) {
            $payment->agreed_total_minor = $plan->agreedTotalMinor;
        }

        return $payment;
    }

    /** @return array<string, string> */
    private function metadata(PaymentPlan $plan): array
    {
        $metadata = [
            'course_id' => (string) $plan->course->id,
            'user_id' => (string) $plan->user->id,
        ];

        if ($plan->intent) {
            $metadata['enrollment_intent_id'] = (string) $plan->intent->id;
        }

        return $metadata;
    }

    /** The one-time state the redirect carries. Only its hash is stored, on the payment. */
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
}
