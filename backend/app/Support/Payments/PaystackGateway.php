<?php

namespace App\Support\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class PaystackGateway implements PaymentGatewayContract
{
    public function __construct(private readonly string $secretKey)
    {
    }

    public function initialize(array $payload): array
    {
        if (! $this->secretKey) {
            throw new RuntimeException('Paystack is not configured.');
        }

        $resp = Http::withToken($this->secretKey)
            ->acceptJson()
            ->post('https://api.paystack.co/transaction/initialize', $payload);

        $data = $resp->json();
        if (! $resp->successful() || ! is_array($data) || ! ($data['status'] ?? false)) {
            throw new RuntimeException('Unable to initialize payment.');
        }

        $url = $data['data']['authorization_url'] ?? null;
        if (! is_string($url) || $url === '') {
            throw new RuntimeException('Payment URL was not generated.');
        }

        return [
            'authorization_url' => $url,
            'raw' => $data,
        ];
    }

    public function verify(string $reference): array
    {
        if (! $this->secretKey) {
            throw new RuntimeException('Paystack is not configured.');
        }

        try {
            $resp = Http::withToken($this->secretKey)
                ->acceptJson()
                ->get('https://api.paystack.co/transaction/verify/' . urlencode($reference));
        } catch (ConnectionException $e) {
            throw new GatewayUnavailableException('Unable to reach the payment provider.', 0, $e);
        }

        $data = $resp->json();
        if (! $resp->successful() || ! is_array($data) || ! ($data['status'] ?? false)) {
            // Says nothing about the transaction itself, so it must not be read as a failed payment.
            throw new GatewayUnavailableException('The payment provider could not confirm this transaction.');
        }

        $status = $data['data']['status'] ?? null;
        $currency = $data['data']['currency'] ?? null;

        return [
            'status' => is_string($status) ? $status : 'unknown',
            'amount_minor' => (int) ($data['data']['amount'] ?? 0),
            'currency' => is_string($currency) ? $currency : null,
            'raw' => $data,
        ];
    }
}
