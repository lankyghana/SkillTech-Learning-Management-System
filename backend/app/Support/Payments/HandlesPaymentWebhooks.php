<?php

namespace App\Support\Payments;

use Symfony\Component\HttpFoundation\HeaderBag;

/**
 * A gateway that can receive its provider's notifications. A gateway without this capability
 * cannot be made the active one: see GatewayManager::isComplete().
 */
interface HandlesPaymentWebhooks
{
    /**
     * Authenticates a notification, then says what it reports.
     *
     * One method on purpose, so that nothing can be read from a notification that has not been
     * authenticated. Only the raw body and the headers are passed in: a signature does not cover
     * the query string.
     *
     * @throws WebhookRejected
     */
    public function readWebhook(string $payload, HeaderBag $headers): WebhookEvent;
}
