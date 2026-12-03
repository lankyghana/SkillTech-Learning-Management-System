<?php

namespace App\Http\Resources\Admin;

use App\Models\SecurityAuditLog;
use App\Support\Audit\Redactor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SecurityAuditLog */
class AuditLogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var SecurityAuditLog $log */
        $log = $this->resource;
        $context = Redactor::clean($log->context ?? []);

        // Entries written before migration 100007 was applied kept the target and reason in context.
        $target = $log->target_type ? ['type' => $log->target_type, 'id' => $log->target_id] : null;
        $reason = $log->reason;
        if ($target === null && is_array($context['target'] ?? null) && isset($context['target']['type'])) {
            $target = ['type' => $context['target']['type'], 'id' => $context['target']['id'] ?? null];
            unset($context['target']);
            if ($reason === null && is_string($context['reason'] ?? null)) {
                $reason = $context['reason'];
                unset($context['reason']);
            }
        }

        return [
            'id' => $log->id,
            'event' => $log->event,
            // `notice.published` belongs to `notice`.
            'category' => explode('.', (string) $log->event, 2)[0],
            'actor' => $log->actor_id || $log->actor_email ? ['id' => $log->actor_id, 'email' => $log->actor_email] : null,
            'subject' => $log->subject_id || $log->subject_email ? ['id' => $log->subject_id, 'email' => $log->subject_email] : null,
            'target' => $target,
            'reason' => $reason,
            'source' => $log->source,
            'ip_address' => $log->ip_address,
            // Redacted when it was written and again here, so that nothing stored earlier by other code
            // can reach a response with a credential-like key.
            'context' => $context ?: null,
            'created_at' => $log->created_at?->toIso8601String(),
        ];
    }
}
