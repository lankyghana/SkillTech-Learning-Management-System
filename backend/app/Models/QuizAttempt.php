<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One student's attempt at a quiz (#19): start time, server-side expiry, submission time,
 * answers and score. The released grade for it is a Grade with quiz_attempt_id set.
 */
class QuizAttempt extends Model
{
    use HasUuids;

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_SUBMITTED = 'submitted';

    /** Submitted, with manual questions still to mark. */
    public const STATUS_AWAITING_REVIEW = 'awaiting_review';

    public const STATUS_GRADED = 'graded';

    /** Time ran out before the student submitted; answers saved so far still count. */
    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_IN_PROGRESS,
        self::STATUS_SUBMITTED,
        self::STATUS_AWAITING_REVIEW,
        self::STATUS_GRADED,
        self::STATUS_EXPIRED,
    ];

    protected $fillable = [
        'quiz_id', 'student_id', 'enrollment_id', 'attempt_no',
        'started_at', 'expires_at', 'submitted_at', 'status', 'auto_score', 'score',
    ];

    protected function casts(): array
    {
        return [
            'attempt_no' => 'integer',
            'started_at' => 'datetime',
            'expires_at' => 'datetime',
            'submitted_at' => 'datetime',
            'auto_score' => 'decimal:2',
            'score' => 'decimal:2',
        ];
    }

    public function quiz(): BelongsTo
    {
        return $this->belongsTo(Quiz::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    public function answers(): HasMany
    {
        return $this->hasMany(QuizAttemptAnswer::class, 'attempt_id');
    }

    public function grade(): HasOne
    {
        return $this->hasOne(Grade::class);
    }

    public function isExpired(?CarbonInterface $now = null): bool
    {
        return $this->expires_at !== null && $this->expires_at->lte($now ?? now());
    }

    /** Answers to manual questions that no instructor has marked yet. */
    public function answersAwaitingReview(): HasMany
    {
        return $this->answers()->whereNull('marked_at')
            ->whereHas('question', fn ($q) => $q->where('marking', QuizQuestion::MARKING_MANUAL));
    }
}
