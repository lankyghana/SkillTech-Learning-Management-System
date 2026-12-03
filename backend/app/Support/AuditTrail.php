<?php

namespace App\Support;

use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Support\Audit\Redactor;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Writes administrator events. Context holds identifiers and reasons only: anything named like a
 * credential is dropped as a second line of defence.
 *
 * Two writers:
 *  - record(): the original security-event writer, whose context is stored as given.
 *  - log(): any administrative change to any resource, with before and after values, a reason
 *    and the request that caused it. Everything it stores, the reason included, is redacted.
 *
 * Code may be uploaded before migration 2026_12_01_100007 has run. Until the `target_type`,
 * `target_id` and `reason` columns exist, log() keeps the same facts inside `context` instead
 * of failing, so the administrator action that is being recorded still goes through.
 */
class AuditTrail
{
    private const FORBIDDEN_CONTEXT = '/pass|token|secret|signature|authorization/i';

    private static ?bool $hasTargetColumns = null;

    /** Whether migration 100007 has added the target and reason columns. */
    public static function hasTargetColumns(): bool
    {
        return self::$hasTargetColumns ??= Schema::hasColumn('security_audit_logs', 'target_type')
            && Schema::hasColumn('security_audit_logs', 'target_id')
            && Schema::hasColumn('security_audit_logs', 'reason');
    }

    /** For tests that change the schema while the process is running. */
    public static function forgetSchemaCache(): void
    {
        self::$hasTargetColumns = null;
    }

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
     * Record an administrative change to a resource. Call it inside the transaction that makes the
     * change. Pass only the fields that matter in $before and $after (changed fields, statuses);
     * never whole records, and never credentials, which are redacted anyway.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  array<string, mixed>  $context  other safe facts about the change
     */
    public static function log(
        string $event,
        ?User $actor,
        string $targetType,
        string|int|null $targetId,
        array $before = [],
        array $after = [],
        ?string $reason = null,
        array $context = [],
        ?User $subject = null,
        string $source = 'api',
    ): void {
        $details = array_filter([
            'before' => $before ?: null,
            'after' => $after ?: null,
        ] + $context, fn ($value) => $value !== null);

        if ($source === 'api') {
            $request = request();
            $details['request'] = ['method' => $request->method(), 'path' => $request->path()];
        }

        $subject ??= $targetType === 'user' && $targetId !== null ? User::query()->find($targetId) : null;

        // A reason is free text typed by a person, so it is redacted like everything else.
        $reason = $reason !== null ? Redactor::text($reason) : null;
        $targetId = $targetId !== null ? (string) $targetId : null;

        $row = [
            'event' => $event,
            'actor_id' => $actor?->id,
            'actor_email' => $actor?->email,
            'subject_id' => $subject?->id,
            'subject_email' => $subject?->email,
            'source' => $source,
            'ip_address' => $source === 'api' ? request()->ip() : null,
        ];

        if (self::hasTargetColumns()) {
            $row += ['target_type' => $targetType, 'target_id' => $targetId, 'reason' => $reason];
        } else {
            // Same facts, kept where the old table can hold them. AuditLogResource reads them back.
            $details['target'] = ['type' => $targetType, 'id' => $targetId];
            if ($reason !== null) {
                $details['reason'] = $reason;
            }
        }

        SecurityAuditLog::create($row + ['context' => Redactor::clean($details) ?: null]);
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
