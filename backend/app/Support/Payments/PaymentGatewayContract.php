<?php

namespace App\Support\Payments;

/**
 * What every payment provider does. Receiving its notifications is a separate capability,
 * HandlesPaymentWebhooks.
 */
interface PaymentGatewayContract
{
    /**
     * Initialize a payment and return an authorization/checkout URL.
     *
     * @return array{authorization_url:string, raw?:mixed}
     */
    public function initialize(array $payload): array;

    /**
     * Verify a payment reference.
     *
     * The status is in these terms, whatever the provider calls them: "success" means paid;
     * "failed" or "reversed" means it will not succeed; anything else may still complete. The
     * amount is in minor units. PaymentSettlement compares both with what was charged.
     *
     * @return array{status:string, amount_minor?:int, currency?:string, raw?:mixed}
     *
     * @throws GatewayUnavailableException the provider could not say; nothing may be changed
     */
    public function verify(string $reference): array;
}
