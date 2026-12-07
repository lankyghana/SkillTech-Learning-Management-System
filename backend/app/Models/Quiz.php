<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A quiz and its configuration (#19): availability window, time limit, attempt limit, marks,
 * publication and results release. Questions are in QuizQuestion; attempts in QuizAttempt.
 */
class Quiz extends Model
{
    use HasUuids;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_PUBLISHED, self::STATUS_CLOSED, self::STATUS_ARCHIVED];

    /** Results (and correct answers) shown as soon as an attempt is marked. */
    public const RELEASE_IMMEDIATE = 'immediate';

    /** Results shown once the quiz closes. */
    public const RELEASE_AFTER_CLOSE = 'after_close';

    /** Results shown when the instructor releases them (results_released_at). */
    public const RELEASE_MANUAL = 'manual';

    public const RESULTS_RELEASES = [self::RELEASE_IMMEDIATE, self::RELEASE_AFTER_CLOSE, self::RELEASE_MANUAL];

    public const SCORING_HIGHEST = 'highest';

    public const SCORING_LATEST = 'latest';

    public const ATTEMPT_SCORINGS = [self::SCORING_HIGHEST, self::SCORING_LATEST];

    protected $fillable = [
        'course_id', 'module_id', 'created_by', 'title', 'instructions',
        'opens_at', 'closes_at', 'duration_minutes', 'max_attempts', 'attempt_scoring',
        'total_marks', 'pass_marks', 'shuffle_questions', 'status', 'results_release',
    ];

    protected function casts(): array
    {
        return [
            'opens_at' => 'datetime',
            'closes_at' => 'datetime',
            'duration_minutes' => 'integer',
            'max_attempts' => 'integer',
            'total_marks' => 'decimal:2',
            'pass_marks' => 'decimal:2',
            'shuffle_questions' => 'boolean',
            'results_released_at' => 'datetime',
            'published_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function module(): BelongsTo
    {
        return $this->belongsTo(CourseModule::class, 'module_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function questions(): HasMany
    {
        return $this->hasMany(QuizQuestion::class)->orderBy('order_index');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(QuizAttempt::class);
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    /** Published, and now is inside the availability window. */
    public function isOpen(?CarbonInterface $now = null): bool
    {
        $now ??= now();

        return $this->status === self::STATUS_PUBLISHED
            && ($this->opens_at === null || $this->opens_at->lte($now))
            && ($this->closes_at === null || $this->closes_at->gt($now));
    }

    /** Attempts the student has used, counting every attempt ever started. */
    public function attemptsUsedBy(User|int $student): int
    {
        return $this->attempts()->where('student_id', $student instanceof User ? $student->getKey() : $student)->count();
    }

    /** Whether the stored configuration lets this student start another attempt now. */
    public function canStartAttempt(User|int $student, ?CarbonInterface $now = null): bool
    {
        return $this->isOpen($now) && $this->attemptsUsedBy($student) < $this->max_attempts;
    }

    /**
     * When an attempt started now must end: the time limit, cut short by the closing time.
     * Null when the quiz has neither.
     */
    public function attemptExpiry(?CarbonInterface $startedAt = null): ?CarbonInterface
    {
        $startedAt ??= now();
        $limit = $this->duration_minutes ? $startedAt->copy()->addMinutes($this->duration_minutes) : null;

        if ($this->closes_at === null) {
            return $limit;
        }

        return $limit === null || $this->closes_at->lt($limit) ? $this->closes_at->copy() : $limit;
    }

    /** Whether students may see results now (scores, feedback and correct answers). */
    public function resultsReleased(?CarbonInterface $now = null): bool
    {
        $now ??= now();

        return match ($this->results_release) {
            self::RELEASE_IMMEDIATE => true,
            self::RELEASE_AFTER_CLOSE => $this->closes_at !== null && $this->closes_at->lte($now),
            default => $this->results_released_at !== null,
        };
    }

    /** Recalculates total_marks from the questions (call before publishing). */
    public function recalculateTotalMarks(): void
    {
        $this->forceFill(['total_marks' => $this->questions()->sum('marks')])->save();
    }
}
