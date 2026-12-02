<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateSettingsRequest;
use App\Models\Setting;
use App\Support\Admin\SettingsRegistry;
use App\Support\AuditTrail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The settings an administrator may change from the dashboard, from an allow-list.
 *
 * Values live in the `settings` table. Nothing here reads or writes the server's environment
 * file or its configuration cache. Payment credentials are not handled here: they stay on
 * PUT /api/payment-gateway, where secrets are write-only.
 */
class SettingsController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->payload()]);
    }

    public function update(UpdateSettingsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $before = [];
        $after = [];
        foreach ($validated as $key => $value) {
            $new = $value === null || $value === '' ? null : (string) $value;
            $old = Setting::getValue($key);
            if ($old !== $new) {
                $before[$key] = $old;
                $after[$key] = $new;
            }
        }

        if ($after !== []) {
            DB::transaction(function () use ($request, $before, $after) {
                Setting::write($after);

                AuditTrail::log('settings.updated', $request->user(), 'settings', 'platform', before: $before, after: $after, context: ['fields' => array_keys($after)]);
            });

            // After the commit, so that no request can cache the old values again in between.
            Setting::flush();
        }

        return response()->json(['data' => $this->payload()]);
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return SettingsRegistry::values() + ['read_only' => SettingsRegistry::readOnly()];
    }
}
