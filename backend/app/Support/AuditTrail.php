<?php

namespace App\Support;

use App\Models\SecurityAuditLog;
use App\Models\User;
use Throwable;

/**
 * Writes administrator security events. Context holds identifiers and reasons only: anything
 * named like a credential is dropped as a second line of defence.
 */
class AuditTrail
{
    private const FORBIDDEN_CONTEXT = '/pass|token|secret|signature|authorization/i';

    /**
     * Record a change. Call it inside the transaction that makes the change, so that no
     * change is kept without its record.
     *
     * @param  string  $source  "api", "console" or "seeder"
     * @param  array<string, mixed>  $context
     */
    public static function record(string $event, ?User $actor, ?User $subject, array $context = [], string $source = 'api'): void
    {
        $context = array_filter(
            $context,
            fn (string $key) => ! preg_match(self::FORBIDDEN_CONTEXT, $key),
            ARRAY_FILTER_USE_KEY,
        );

        SecurityAuditLog::create([
            'event' => $event,
            'actor_id' => $actor?->id,
            'actor_email' => $actor?->email,
            'subject_id' => $subject?->id,
            'subject_email' => $subject?->email,
            'source' => $source,
            'ip_address' => $source === 'api' ? request()->ip() : null,
            'context' => $context ?: null,
        ]);
    }

    /**
     * Record an attempt that was refused. A failure to write must not change the refusal.
     *
     * @param  array<string, mixed>  $context
     */
    public static function recordRefusal(string $event, ?User $actor, ?User $subject, array $context = []): void
    {
        try {
            $request = request();
            self::record($event, $actor, $subject, $context + [
                'method' => $request->method(),
                'path' => $request->path(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
