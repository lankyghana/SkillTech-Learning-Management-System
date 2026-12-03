<?php

namespace App\Support\Admin;

use App\Models\Setting;
use App\Support\Currency;
use App\Support\Payments\GatewaySettings;

/**
 * The platform settings an administrator may change here, and how each is validated.
 *
 * An allow-list, not a pass-through: a key that is not listed cannot be written, whatever the
 * request says. Values are saved in the `settings` table (never in `.env`), and read through
 * the cached Setting model so existing caching behaviour is unchanged.
 *
 * Deliberately NOT editable here:
 *  - payment gateway credentials: their own endpoint (PUT /api/payment-gateway) keeps secrets
 *    write-only;
 *  - the platform currency and the enrolment fee: existing endpoints with their own rules.
 * They appear in the read-only part of the response so one screen can show everything.
 */
final class SettingsRegistry
{
    public const PLATFORM_NAME = 'platform_name';

    public const SUPPORT_EMAIL = 'support_email';

    public const SUPPORT_PHONE = 'support_phone';

    public const DEFAULT_GRACE_DAYS = 'default_installment_grace_days';

    /** @return array<string, array{group: string, rules: list<mixed>, label: string}> */
    public static function editable(): array
    {
        return [
            self::PLATFORM_NAME => ['group' => 'general', 'label' => 'Platform name', 'rules' => ['nullable', 'string', 'max:100']],
            self::SUPPORT_EMAIL => ['group' => 'general', 'label' => 'Support email', 'rules' => ['nullable', 'string', 'email', 'max:191']],
            self::SUPPORT_PHONE => ['group' => 'general', 'label' => 'Support phone', 'rules' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+()\-\s]{5,30}$/']],
            self::DEFAULT_GRACE_DAYS => ['group' => 'payment', 'label' => 'Default installment grace days', 'rules' => ['nullable', 'integer', 'min:0', 'max:90']],
        ];
    }

    /** Validation rules for a request body: every key optional, unknown keys refused by the caller. */
    public static function rules(): array
    {
        $rules = [];
        foreach (self::editable() as $key => $definition) {
            // array_merge, not "+": both lists are indexed from 0, and a union would drop the rules that collide.
            $rules[$key] = array_merge(['sometimes'], $definition['rules']);
        }

        return $rules;
    }

    public static function defaultGraceDays(): int
    {
        return max(0, min(90, (int) Setting::getValue(self::DEFAULT_GRACE_DAYS, '0')));
    }

    /**
     * Current values of the editable settings, with their defaults.
     *
     * @return array<string, array<string, string|int|null>>
     */
    public static function values(): array
    {
        return [
            'general' => [
                self::PLATFORM_NAME => Setting::getValue(self::PLATFORM_NAME) ?? (string) config('app.name'),
                self::SUPPORT_EMAIL => Setting::getValue(self::SUPPORT_EMAIL),
                self::SUPPORT_PHONE => Setting::getValue(self::SUPPORT_PHONE),
            ],
            'payment' => [
                self::DEFAULT_GRACE_DAYS => self::defaultGraceDays(),
            ],
        ];
    }

    /**
     * Settings that exist but are changed elsewhere. Never includes a secret: credentials are
     * reported only as "configured or not".
     *
     * @return array<string, array<string, mixed>>
     */
    public static function readOnly(): array
    {
        return [
            'payment' => [
                'platform_currency' => Currency::forCourse(null) ?: null,
                'active_gateway' => GatewaySettings::activeGateway() ?: null,
                'paystack_public_key_set' => GatewaySettings::paystackPublicKey() !== '',
                'paystack_secret_key_set' => GatewaySettings::paystackSecretKey() !== '',
                'edit_with' => 'PUT /api/payment-gateway and PUT /api/platform-settings/currency',
            ],
            'enrollment' => [
                'enrollment_fee' => (float) Setting::getValue('enrollment_fee', '0'),
                'edit_with' => 'PUT /api/platform-settings/enrollment-fee',
            ],
        ];
    }
}
