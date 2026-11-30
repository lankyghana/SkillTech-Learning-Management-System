<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Support\Payments\GatewaySettings;
use App\Support\Payments\PaymentSettlement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class WebhookController extends Controller
{
    public function paystack(Request $request)
    {
        $secretKey = GatewaySettings::paystackSecretKey();
        if (! $secretKey) {
            return response()->json(['message' => 'Paystack is not configured'], 400);
        }

        $signature = (string) $request->header('x-paystack-signature');
        $payload = $request->getContent();

        // Constant-time comparison, so response timing reveals nothing about the expected value.
        if (! hash_equals(hash_hmac('sha512', $payload, $secretKey), $signature)) {
            Log::warning('Invalid Paystack webhook signature.', ['ip' => $request->ip()]);

            return response()->json(['message' => 'Invalid signature'], 401);
        }

        // Only the signed body is read: the signature does not cover the query string.
        $body = json_decode($payload, true);
        $event = is_array($body) ? ($body['event'] ?? null) : null;

        if (! is_string($event) || $event === '') {
            return response()->json(['message' => 'Invalid payload'], 400);
        }

        if ($event === 'charge.success') {
            $data = $body['data'] ?? null;
            $reference = is_array($data) ? ($data['reference'] ?? null) : null;
            if (! is_string($reference) || $reference === '') {
                return response()->json(['message' => 'No reference found in payload'], 400);
            }

            /** @var Payment|null $payment */
            $payment = Payment::query()
                ->where('reference', $reference)
                ->orWhere('paystack_reference', $reference)
                ->first();

            if (! $payment) {
                Log::info('Paystack webhook: Payment not found', ['reference' => $reference]);

                return response()->json(['message' => 'Payment not found'], 404);
            }

            // Idempotency check
            if ($payment->status === 'successful') {
                return response()->json(['message' => 'Payment already verified'], 200);
            }

            // Explicitly verify with Paystack to be absolutely secure and get the authoritative payload.
            // Any non-2xx response makes Paystack deliver the event again later.
            try {
                $outcome = PaymentSettlement::settle($payment, $reference);
            } catch (\Exception $e) {
                Log::error('Paystack webhook: payment could not be processed', ['error' => $e->getMessage()]);

                return response()->json(['message' => 'Payment could not be processed'], 502);
            }

            $rejection = match ($outcome) {
                PaymentSettlement::SUCCESSFUL => null,
                PaymentSettlement::PENDING => ['Payment not yet confirmed', 409],
                PaymentSettlement::AMOUNT_MISMATCH => ['Amount mismatch', 400],
                PaymentSettlement::CURRENCY_MISMATCH => ['Currency mismatch', 400],
                default => ['Payment verification failed', 400],
            };

            if ($rejection) {
                return response()->json(['message' => $rejection[0]], $rejection[1]);
            }
        }

        return response()->json(['message' => 'Webhook received']);
    }
}
