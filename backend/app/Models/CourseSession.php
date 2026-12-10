<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A live session of a course: a time, a meeting link and a duration. Administrators schedule them;
 * students enrolled in the course see them. A cancelled session is kept, never deleted.
 */
class CourseSession extends Model
{
    use HasUuids;

    public const SCHEDULED = 'scheduled';

    public const LIVE = 'live';

    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::SCHEDULED, self::LIVE, self::COMPLETED, self::CANCELLED];

    public const MIN_DURATION = 15;

    /** Under a day, so that a session never runs into the next one's date. */
    public const MAX_DURATION = 480;

    protected $fillable = ['course_id', 'title', 'description', 'meeting_link', 'scheduled_at', 'duration_minutes', 'status'];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'duration_minutes' => 'integer',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class, 'course_id');
    }

    /**
     * What "upcoming" means everywhere: marked live, or still scheduled and starting now or later.
     * Works on an Eloquent or a plain query builder, so the student dashboard shares the rule.
     *
     * @param  Builder|\Illuminate\Database\Query\Builder  $query
     * @return Builder|\Illuminate\Database\Query\Builder
     */
    public static function upcoming($query, string $table = 'course_sessions')
    {
        return $query->where(function ($inner) use ($table) {
            $inner->where("{$table}.status", self::LIVE)
                ->orWhere(fn ($scheduled) => $scheduled
                    ->where("{$table}.status", self::SCHEDULED)
                    ->where("{$table}.scheduled_at", '>=', now()));
        });
    }

    /**
     * A stored time as ISO 8601 with its offset. A bare "2026-12-12 10:00:00" is read by a browser
     * as its own local time, which is wrong for everyone outside the server's zone.
     */
    public static function iso(mixed $value): string
    {
        return Carbon::parse((string) $value, config('app.timezone'))->toIso8601String();
    }
}
