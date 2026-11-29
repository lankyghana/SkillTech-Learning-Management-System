<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Append-only history of administrator security events. Written through App\Support\AuditTrail.
 * No route reads or changes it.
 */
class SecurityAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'event',
        'actor_id',
        'actor_email',
        'subject_id',
        'subject_email',
        'source',
        'ip_address',
        'context',
    ];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        $refuse = function (): void {
            throw new LogicException('Audit records cannot be changed or deleted.');
        };

        static::updating($refuse);
        static::deleting($refuse);
    }
}
