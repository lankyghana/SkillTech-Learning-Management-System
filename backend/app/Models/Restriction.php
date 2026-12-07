<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A restriction placed on a student's account or on one enrolment, kept as history after it is
 * released (#18). Active while released_at is empty. A restriction is released, never deleted.
 * restricted_by and released_by name the administrator who acted (empty = the system).
 *
 * The flags users.status and enrollments.access_locked remain what the app checks for access;
 * whoever sets or clears a flag records it here as well.
 */
class Restriction extends Model
{
    use HasUuids;

    public const SCOPE_ACCOUNT = 'account';

    public const SCOPE_ENROLLMENT = 'enrollment';

    public const SCOPES = [self::SCOPE_ACCOUNT, self::SCOPE_ENROLLMENT];

    /** An installment stayed unpaid past its grace period. */
    public const REASON_OVERDUE_INSTALLMENT = 'overdue_installment';

    /** An administrator restricted the student by hand. */
    public const REASON_MANUAL = 'manual';

    /** A conduct or policy decision. */
    public const REASON_POLICY = 'policy';

    /** Recorded from a flag that was set before restriction records existed. */
    public const REASON_LEGACY_FLAG = 'legacy_flag';

    public const REASONS = [
        self::REASON_OVERDUE_INSTALLMENT,
        self::REASON_MANUAL,
        self::REASON_POLICY,
        self::REASON_LEGACY_FLAG,
    ];

    /** Released automatically once the overdue installments are paid. */
    public const RELEASE_OVERDUE_SETTLED = 'overdue_settled';

    /** Released automatically once the whole balance is paid. */
    public const RELEASE_FULLY_SETTLED = 'fully_settled';

    /** Only an administrator can release it. */
    public const RELEASE_ADMIN_ONLY = 'admin_only';

    public const RELEASE_CONDITIONS = [
        self::RELEASE_OVERDUE_SETTLED,
        self::RELEASE_FULLY_SETTLED,
        self::RELEASE_ADMIN_ONLY,
    ];

    /** How a restriction ended. */
    public const RELEASED_CONDITION_MET = 'condition_met';

    public const RELEASED_ADMIN_OVERRIDE = 'admin_override';

    protected $fillable = [
        'user_id',
        'scope',
        'enrollment_id',
        'student_installment_id',
        'reason',
        'note',
        'release_condition',
        'restricted_at',
        'restricted_by',
    ];

    protected function casts(): array
    {
        return [
            'restricted_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    public function installment(): BelongsTo
    {
        return $this->belongsTo(StudentInstallment::class, 'student_installment_id');
    }

    public function restrictedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'restricted_by');
    }

    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('released_at');
    }

    public function isActive(): bool
    {
        return $this->released_at === null;
    }

    /**
     * Ends the restriction and keeps the row. With an administrator it is recorded as an
     * override; without one, as the release condition being met. Does not clear the access
     * flag itself.
     */
    public function release(?User $by = null, ?string $note = null): void
    {
        $this->forceFill([
            'released_at' => now(),
            'released_by' => $by?->getKey(),
            'release_type' => $by ? self::RELEASED_ADMIN_OVERRIDE : self::RELEASED_CONDITION_MET,
            'release_note' => $note,
        ])->save();
    }
}
