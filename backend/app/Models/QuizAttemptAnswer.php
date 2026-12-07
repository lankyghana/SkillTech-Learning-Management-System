<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A student's answer to one question in one attempt (#19). One row per question per attempt;
 * saving again overwrites it. Auto questions get is_correct and marks_awarded when submitted;
 * manual questions get them when an instructor marks them (marked_by, marked_at).
 */
class QuizAttemptAnswer extends Model
{
    use HasUuids;

    protected $fillable = [
        'attempt_id', 'question_id', 'selected_option_ids', 'answer_text',
        'is_correct', 'marks_awarded', 'feedback', 'marked_by', 'marked_at', 'saved_at',
    ];

    protected function casts(): array
    {
        return [
            'selected_option_ids' => 'array',
            'is_correct' => 'boolean',
            'marks_awarded' => 'decimal:2',
            'marked_at' => 'datetime',
            'saved_at' => 'datetime',
        ];
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(QuizAttempt::class, 'attempt_id');
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(QuizQuestion::class, 'question_id');
    }

    public function marker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marked_by');
    }
}
