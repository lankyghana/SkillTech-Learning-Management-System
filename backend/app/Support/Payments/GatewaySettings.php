<?php

namespace App\Support\Payments;

use App\Models\Setting;

class GatewaySettings
{
    public const KEY_ACTIVE_GATEWAY = 'payment_active_gateway';

    public const KEY_PAYSTACK_PUBLIC = 'paystack_public_key';

    public const KEY_PAYSTACK_SECRET = 'paystack_secret_key';

    public const KEY_BULKCLIX_BASE_URL = 'bulkclix_base_url';

    public const KEY_BULKCLIX_API_KEY = 'bulkclix_api_key';

    public static function activeGateway(): string
    {
        return self::value(self::KEY_ACTIVE_GATEWAY, 'payments.gateway');
    }

    public static function paystackPublicKey(): string
    {
        return self::value(self::KEY_PAYSTACK_PUBLIC, 'payments.paystack.public_key');
    }

    public static function paystackSecretKey(): string
    {
        return self::value(self::KEY_PAYSTACK_SECRET, 'payments.paystack.secret_key');
    }

    public static function bulkclixBaseUrl(): string
    {
        return self::value(self::KEY_BULKCLIX_BASE_URL, 'payments.bulkclix.base_url');
    }

    public static function bulkclixApiKey(): string
    {
        return self::value(self::KEY_BULKCLIX_API_KEY, 'payments.bulkclix.api_key');
    }

    /**
     * A value saved by an administrator takes precedence over the server configuration.
     * Empty string means not configured.
     */
    private static function value(string $setting, string $configKey): string
    {
        $saved = trim((string) Setting::getValue($setting));

        return $saved !== '' ? $saved : trim((string) config($configKey));
    }
}
