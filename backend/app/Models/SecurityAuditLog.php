<?php

namespace App\Models;

use App\Support\Audit\AppendOnlyBuilder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Append-only history of administrator activity. Written through App\Support\AuditTrail and read
 * through the admin audit endpoints. No route changes or removes an entry.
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
        'target_type',
        'target_id',
        'reason',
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

    public function newEloquentBuilder($query): AppendOnlyBuilder
    {
        return new AppendOnlyBuilder($query);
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
