<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class Grade extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'submission_id',
        'quiz_attempt_id',
        'score',
        'max_score',
        'feedback',
        'graded_by',
        'released_at',
        'released_by',
    ];

    protected $casts = [
        'score' => 'decimal:2',
        'max_score' => 'decimal:2',
        'released_at' => 'datetime',
    ];

    /**
     * #19: a grade belongs to exactly one submission or quiz attempt, and every change to its
     * marks, feedback or release is kept in grade_revisions.
     */
    protected static function booted(): void
    {
        static::saving(function (Grade $grade) {
            if (($grade->submission_id === null) === ($grade->quiz_attempt_id === null)) {
                throw new LogicException('A grade must belong to exactly one submission or quiz attempt.');
            }
        });

        // Not "saved": wasRecentlyCreated stays true on the instance that created the grade, so a
        // later save that changed nothing would write another revision.
        static::created(fn (Grade $grade) => $grade->recordRevision());

        static::updated(function (Grade $grade) {
            if ($grade->wasChanged(['score', 'max_score', 'feedback', 'released_at'])) {
                $grade->recordRevision();
            }
        });
    }

    private function recordRevision(): void
    {
        // A grade created without max_score gets the column's default in the database, but this
        // instance does not hold it, and a revision with no maximum would be refused.
        $maxScore = $this->max_score ?? static::query()->whereKey($this->getKey())->value('max_score');

        $this->revisions()->create([
            'score' => $this->score,
            'max_score' => $maxScore,
            'feedback' => $this->feedback,
            'released_at' => $this->released_at,
            'changed_by' => auth()->id() ?? $this->graded_by,
        ]);
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(Submission::class);
    }

    public function grader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'graded_by');
    }

    /** The quiz attempt this grade is for, when it is a quiz grade (#19). */
    public function quizAttempt(): BelongsTo
    {
        return $this->belongsTo(QuizAttempt::class);
    }

    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    /** Every saved version of this grade, oldest first (#19). */
    public function revisions(): HasMany
    {
        return $this->hasMany(GradeRevision::class)->orderBy('created_at');
    }

    /** Grades students may see (#19). */
    public function scopeReleased($query)
    {
        return $query->whereNotNull('released_at');
    }

    public function isReleased(): bool
    {
        return $this->released_at !== null;
    }

    /** Makes the grade visible to the student. */
    public function release(?User $by = null): void
    {
        $this->forceFill(['released_at' => now(), 'released_by' => $by?->getKey()])->save();
    }
}
