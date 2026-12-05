<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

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

    public const STATUS_UPCOMING = 'upcoming';

    public const STATUS_CURRENT = 'current';

    public const STATUS_ENDED = 'ended';

    public const STATUS_CANCELLED = 'cancelled';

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

    /**
     * Period days are stored as plain YYYY-MM-DD text. The `date` cast alone would store
     * "YYYY-MM-DD 00:00:00", which SQLite compares as text, so an assignment starting today would
     * not count as current (scopeCurrent compares with today's date).
     */
    protected function startsOn(): Attribute
    {
        return Attribute::set(fn ($value) => self::day($value));
    }

    protected function endsOn(): Attribute
    {
        return Attribute::set(fn ($value) => self::day($value));
    }

    private static function day(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : Carbon::parse($value)->toDateString();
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

    /**
     * Where the assignment stands today: upcoming, current, ended, or cancelled. A cancelled
     * assignment was ended before it started, so its period is empty (ends the day before it
     * starts) and it never gave access.
     */
    public function status(): string
    {
        $today = now()->startOfDay();

        return match (true) {
            $this->ends_on !== null && $this->ends_on < $this->starts_on => self::STATUS_CANCELLED,
            $this->starts_on > $today => self::STATUS_UPCOMING,
            $this->ends_on !== null && $this->ends_on < $today => self::STATUS_ENDED,
            default => self::STATUS_CURRENT,
        };
    }

    /** Assignments that give access on some day, i.e. not cancelled (their period is not empty). */
    public function scopeNotCancelled(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhereColumn('ends_on', '>=', 'starts_on'));
    }

    public function isCurrent(): bool
    {
        $today = now()->startOfDay();

        return $this->starts_on <= $today && ($this->ends_on === null || $this->ends_on >= $today);
    }
}
