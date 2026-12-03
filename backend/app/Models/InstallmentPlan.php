<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An administrator-defined way to pay a course fee in parts. A plan describes; it does not bill.
 * What a student owes is decided by the enrolment and the payments made. A plan only becomes
 * part of an enrolment when a schedule is issued from it (see StudentInstallment).
 */
class InstallmentPlan extends Model
{
    use HasUuids;

    public const DRAFT = 'draft';

    public const ACTIVE = 'active';

    public const RETIRED = 'retired';

    protected $fillable = [
        'course_id',
        'name',
        'currency',
        'total_minor',
        'installment_count',
        'grace_days',
        'status',
        'version',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'total_minor' => 'integer',
            'installment_count' => 'integer',
            'grace_days' => 'integer',
            'version' => 'integer',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InstallmentPlanItem::class, 'plan_id')->orderBy('sequence');
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(StudentInstallment::class, 'plan_id');
    }
}
