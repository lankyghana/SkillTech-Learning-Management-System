<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\Payments\GatewaySettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class PaymentGatewayController extends Controller
{
    private const CREDENTIALS = [
        'paystack_public_key' => GatewaySettings::KEY_PAYSTACK_PUBLIC,
        'paystack_secret_key' => GatewaySettings::KEY_PAYSTACK_SECRET,
        'bulkclix_base_url' => GatewaySettings::KEY_BULKCLIX_BASE_URL,
        'bulkclix_api_key' => GatewaySettings::KEY_BULKCLIX_API_KEY,
    ];

    public function show(Request $request)
    {
        if (! $request->user() || ! $request->user()->isAdmin()) {
            throw new \Illuminate\Auth\Access\AuthorizationException();
        }

        $public = GatewaySettings::paystackPublicKey();

        return response()->json([
            'data' => [
                'active_gateway' => GatewaySettings::activeGateway(),
                'paystack_public_key' => Str::startsWith($public, 'sk_') ? '' : $public,
                'paystack_secret_key_set' => GatewaySettings::paystackSecretKey() !== '',
                'bulkclix_base_url' => GatewaySettings::bulkclixBaseUrl(),
                'bulkclix_api_key_set' => GatewaySettings::bulkclixApiKey() !== '',
            ],
        ]);
    }

    public function update(Request $request)
    {
        if (! $request->user() || ! $request->user()->isAdmin()) {
            throw new \Illuminate\Auth\Access\AuthorizationException();
        }

        $validated = $request->validate([
            'active_gateway' => 'required|string|in:paystack,bulkclix',
            'paystack_public_key' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/\Apk_(test|live)_[A-Za-z0-9_-]+\z/'],
            'paystack_secret_key' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/\Ask_(test|live)_[A-Za-z0-9_-]+\z/'],
            'bulkclix_base_url' => ['sometimes', 'nullable', 'string', 'max:255', 'url:https'],
            'bulkclix_api_key' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/\A[\x21-\x7e]+\z/'],
        ], [
            'paystack_public_key.regex' => 'Enter a Paystack public key. It starts with pk_test_ or pk_live_ and has no spaces.',
            'paystack_secret_key.regex' => 'Enter a Paystack secret key. It starts with sk_test_ or sk_live_ and has no spaces.',
            'bulkclix_api_key.regex' => 'The Bulkclix API key cannot contain spaces or special control characters.',
        ]);

        if ($validated['active_gateway'] === 'bulkclix') {
            throw ValidationException::withMessages([
                'active_gateway' => 'Bulkclix is not supported yet. Please use Paystack.',
            ]);
        }

        $changes = [GatewaySettings::KEY_ACTIVE_GATEWAY => $validated['active_gateway']];
        foreach (self::CREDENTIALS as $field => $setting) {
            if (filled($validated[$field] ?? null)) {
                $changes[$setting] = $validated[$field];
            }
        }

        $this->checkPaystackKeys($changes);

        try {
            Setting::setValues($changes);
        } catch (Throwable $e) {
            Log::error('Payment gateway settings could not be saved.', ['exception' => $e::class]);

            return response()->json(['message' => 'The settings could not be saved. Nothing was changed.'], 500);
        }

        return $this->show($request);
    }

    private function checkPaystackKeys(array $changes): void
    {
        $current = [
            GatewaySettings::KEY_PAYSTACK_PUBLIC => GatewaySettings::paystackPublicKey(),
            GatewaySettings::KEY_PAYSTACK_SECRET => GatewaySettings::paystackSecretKey(),
        ];
        $public = $changes[GatewaySettings::KEY_PAYSTACK_PUBLIC] ?? $current[GatewaySettings::KEY_PAYSTACK_PUBLIC];
        $secret = $changes[GatewaySettings::KEY_PAYSTACK_SECRET] ?? $current[GatewaySettings::KEY_PAYSTACK_SECRET];

        if ($public === '' || $secret === '') {
            throw ValidationException::withMessages([
                'active_gateway' => 'Paystack needs both a public key and a secret key.',
            ]);
        }

        $changed = $public !== $current[GatewaySettings::KEY_PAYSTACK_PUBLIC]
            || $secret !== $current[GatewaySettings::KEY_PAYSTACK_SECRET];
        $mode = fn (string $key) => preg_match('/\A[ps]k_(test|live)_/', $key, $found) ? $found[1] : null;

        if ($changed && $mode($public) && $mode($secret) && $mode($public) !== $mode($secret)) {
            throw ValidationException::withMessages([
                'paystack_secret_key' => 'The public and secret keys must both be test keys or both be live keys.',
            ]);
        }
    }
}
