<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One scheduled part of an enrolment's fee, copied from a plan item when the schedule was issued.
 * Later edits to the plan do not change it. It stores no paid amount: what has been paid is
 * worked out from the enrolment's successful payments (App\Services\Admin\InstallmentSchedule).
 */
class StudentInstallment extends Model
{
    use HasUuids;

    protected $fillable = [
        'enrollment_id',
        'plan_id',
        'plan_version',
        'sequence',
        'amount_minor',
        'currency',
        'due_on',
        'grace_ends_on',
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
}
