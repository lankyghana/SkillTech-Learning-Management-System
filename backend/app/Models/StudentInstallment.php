<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One scheduled part of an enrolment's fee, copied from a plan item when the schedule was issued.
 * Later edits to the plan do not change it. It stores no paid amount: what has been paid is
 * worked out from the enrolment's successful payments (App\Services\Admin\InstallmentSchedule).
 */
class StudentInstallment extends Model
{
    use HasUuids;

    public const STATUS_UPCOMING = 'upcoming';

    public const STATUS_DUE = 'due';

    public const STATUS_OVERDUE = 'overdue';

    public const STATUS_PAID = 'paid';

    public const STATUS_WAIVED = 'waived';

    public const STATUS_SUPERSEDED = 'superseded';

    public const STATUSES = [
        self::STATUS_UPCOMING,
        self::STATUS_DUE,
        self::STATUS_OVERDUE,
        self::STATUS_PAID,
        self::STATUS_WAIVED,
        self::STATUS_SUPERSEDED,
    ];

    protected $fillable = [
        'enrollment_id',
        'plan_id',
        'plan_version',
        'sequence',
        'amount_minor',
        'currency',
        'due_on',
        'grace_ends_on',
        'status',
        'issued_by',
        'superseded_at',
    ];

    protected function casts(): array
    {
        return [
            'plan_version' => 'integer',
            'sequence' => 'integer',
            'amount_minor' => 'integer',
            'due_on' => 'date',
            'grace_ends_on' => 'date',
            'superseded_at' => 'datetime',
        ];
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(InstallmentPlan::class, 'plan_id');
    }

    /** The payments recorded against this installment (#18). */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class, 'student_installment_id');
    }

    /** Amount paid so far, in minor units: the sum of its allocations (#18). */
    public function paidMinor(): int
    {
        return (int) $this->allocations()->sum('amount_minor');
    }

    /** Amount still owed on this installment, in minor units (never below zero). */
    public function outstandingMinor(): int
    {
        if (in_array($this->status, [self::STATUS_WAIVED, self::STATUS_SUPERSEDED], true)) {
            return 0;
        }

        return max(0, (int) $this->amount_minor - $this->paidMinor());
    }

    /** Restrictions placed because this installment went overdue (#18). */
    public function restrictions(): HasMany
    {
        return $this->hasMany(Restriction::class, 'student_installment_id');
    }
}
