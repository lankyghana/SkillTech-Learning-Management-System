<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Payments\GatewayManager;
use App\Support\Payments\HandlesPaymentWebhooks;
use App\Support\Payments\PaymentSettlement;
use App\Support\Payments\WebhookRejected;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Receives payment providers' notifications. How one is authenticated and read is the gateway's
 * business (HandlesPaymentWebhooks); this settles what it reports and answers the provider.
 */
class WebhookController extends Controller
{
    /** @param string $gateway set by the route, never by the sender */
    public function handle(Request $request, string $gateway): JsonResponse
    {
        $receiver = GatewayManager::resolve($gateway);
        abort_unless($receiver instanceof HandlesPaymentWebhooks, 404);

        $provider = ucfirst($gateway);

        try {
            $event = $receiver->readWebhook($request->getContent(), $request->headers);
        } catch (WebhookRejected $e) {
            if ($e->badSignature) {
                Log::warning("Invalid {$provider} webhook signature.", ['ip' => $request->ip()]);
            }

            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        $reference = $event->reference;
        if ($reference === null) {
            return $this->received();
        }

        $payment = PaymentSettlement::findByReference($reference);

        if (! $payment) {
            Log::info("{$provider} webhook: Payment not found", ['reference' => $reference]);

            return response()->json(['message' => 'Payment not found'], 404);
        }

        // Idempotency check
        if ($payment->status === PaymentSettlement::SUCCESSFUL) {
            return response()->json(['message' => 'Payment already verified'], 200);
        }

        // The provider is asked again for the authoritative result.
        // Any non-2xx response makes it deliver the event again later.
        try {
            $outcome = PaymentSettlement::settle($payment, $reference);
        } catch (\Exception $e) {
            Log::error("{$provider} webhook: payment could not be processed", ['error' => $e->getMessage()]);

            return response()->json(['message' => 'Payment could not be processed'], 502);
        }

        $rejection = match ($outcome) {
            PaymentSettlement::SUCCESSFUL => null,
            PaymentSettlement::PENDING => ['Payment not yet confirmed', 409],
            PaymentSettlement::AMOUNT_MISMATCH => ['Amount mismatch', 400],
            PaymentSettlement::CURRENCY_MISMATCH => ['Currency mismatch', 400],
            default => ['Payment verification failed', 400],
        };

        return $rejection
            ? response()->json(['message' => $rejection[0]], $rejection[1])
            : $this->received();
    }

    private function received(): JsonResponse
    {
        return response()->json(['message' => 'Webhook received']);
    }
}
