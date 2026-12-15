<?php

namespace App\Models;

use App\Support\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * A restriction placed on a student's account or on one enrolment, kept as history after it is
 * released (#18). Active while released_at is empty. A restriction is released, never deleted.
 * restricted_by and released_by name the administrator who acted (empty = the system).
 *
 * The flags users.status and enrollments.access_locked remain what the app checks for access;
 * whoever sets or clears a flag records it here as well.
 *
 * Applying, overriding and releasing are audited here (#9), so no caller can forget. Write
 * restrictions through this model: a query-builder insert or update would skip the audit.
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

    /**
     * What ended the restriction, kept for the audit entry that its release writes. Set by
     * release() just before the save, and never stored on the row.
     *
     * @var array<string, mixed>
     */
    private array $releaseTrigger = [];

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

    /** The change and its audit entry are kept together or not at all. */
    public function save(array $options = [])
    {
        return DB::transaction(fn () => parent::save($options));
    }

    protected static function booted(): void
    {
        static::created(function (self $restriction): void {
            $restriction->audit('restriction.applied', $restriction->restricted_by, $restriction->note, [], [
                'release_condition' => $restriction->release_condition,
                'restricted_at' => $restriction->restricted_at?->toIso8601String(),
            ]);
        });

        static::updated(function (self $restriction): void {
            if (! $restriction->wasChanged('released_at') || $restriction->released_at === null) {
                return;
            }

            $restriction->audit(
                $restriction->release_type === self::RELEASED_ADMIN_OVERRIDE ? 'restriction.overridden' : 'restriction.released',
                $restriction->released_by,
                $restriction->release_note,
                ['released_at' => null],
                ['released_at' => $restriction->released_at->toIso8601String(), 'release_type' => $restriction->release_type]
                    + ($restriction->releaseTrigger ? ['release_trigger' => $restriction->releaseTrigger] : []),
            );
        });

        static::deleting(function (): void {
            throw new LogicException('A restriction is released, never deleted.');
        });
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(string $event, ?int $actorId, ?string $why, array $before, array $after): void
    {
        AuditTrail::log(
            $event,
            $actorId ? User::query()->find($actorId) : null,
            'restriction',
            $this->getKey(),
            before: $before,
            after: $after,
            reason: $why,
            context: [
                'scope' => $this->scope,
                'enrollment_id' => $this->enrollment_id,
                'restriction_reason' => $this->reason,
            ],
            subject: User::query()->find($this->user_id),
            source: request()->route() ? 'api' : 'console',
        );
    }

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
     * override, which needs their reason; without one, as the release condition being met.
     * One already released is left as it is. Does not clear the access flag itself.
     *
     * @param  array<string, mixed>  $trigger  what made the release condition true (an event such as a confirmed payment); written to the audit entry
     */
    public function release(?User $by = null, ?string $note = null, array $trigger = []): void
    {
        if ($by && trim((string) $note) === '') {
            throw new InvalidArgumentException('Overriding a restriction needs a reason.');
        }

        if (! $this->isActive()) {
            return;
        }

        $this->releaseTrigger = $trigger;
        $this->forceFill([
            'released_at' => now(),
            'released_by' => $by?->getKey(),
            'release_type' => $by ? self::RELEASED_ADMIN_OVERRIDE : self::RELEASED_CONDITION_MET,
            'release_note' => $note,
        ])->save();
    }
}
