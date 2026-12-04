<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An instructor's assignment to a course for a period (SRS ADM-046, INS-003, INS-052; #17).
 * Current when starts_on <= today and ends_on is empty or today or later.
 * End an assignment by setting ends_on; never delete it (it is history).
 */
class CourseInstructor extends Model
{
    use HasUuids;

    public const ROLE_LEAD = 'lead';

    public const ROLE_ASSISTANT = 'assistant';

    public const ROLES = [self::ROLE_LEAD, self::ROLE_ASSISTANT];

    protected $table = 'course_instructors';

    protected $fillable = [
        'course_id',
        'instructor_id',
        'role',
        'starts_on',
        'ends_on',
        'capabilities',
        'assigned_by',
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'capabilities' => 'array',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function instructor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'instructor_id');
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /** Assignments in force on the given day (default today). */
    public function scopeCurrent(Builder $query, $date = null): void
    {
        $day = ($date ?? now())->toDateString();

        $query->where('starts_on', '<=', $day)
            ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $day));
    }

    public function isCurrent(): bool
    {
        $today = now()->startOfDay();

        return $this->starts_on <= $today && ($this->ends_on === null || $this->ends_on >= $today);
    }
}
