<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One question in a quiz (#19). `marking` says who marks it: 'auto' questions are marked from
 * the options' is_correct; 'manual' questions wait for an instructor (#73).
 */
class QuizQuestion extends Model
{
    use HasUuids;

    public const TYPE_MULTIPLE_CHOICE = 'multiple_choice';

    public const TYPE_MULTIPLE_RESPONSE = 'multiple_response';

    public const TYPE_TRUE_FALSE = 'true_false';

    public const TYPE_SHORT_ANSWER = 'short_answer';

    public const TYPE_ESSAY = 'essay';

    public const TYPES = [
        self::TYPE_MULTIPLE_CHOICE,
        self::TYPE_MULTIPLE_RESPONSE,
        self::TYPE_TRUE_FALSE,
        self::TYPE_SHORT_ANSWER,
        self::TYPE_ESSAY,
    ];

    public const MARKING_AUTO = 'auto';

    public const MARKING_MANUAL = 'manual';

    /** Default marking for each type. Short answers can be switched to auto with settings.accepted_answers. */
    public const DEFAULT_MARKING = [
        self::TYPE_MULTIPLE_CHOICE => self::MARKING_AUTO,
        self::TYPE_MULTIPLE_RESPONSE => self::MARKING_AUTO,
        self::TYPE_TRUE_FALSE => self::MARKING_AUTO,
        self::TYPE_SHORT_ANSWER => self::MARKING_MANUAL,
        self::TYPE_ESSAY => self::MARKING_MANUAL,
    ];

    protected $fillable = ['quiz_id', 'type', 'marking', 'prompt', 'marks', 'order_index', 'model_answer', 'settings'];

    /** The model answer is for instructors only. */
    protected $hidden = ['model_answer'];

    protected function casts(): array
    {
        return [
            'marks' => 'decimal:2',
            'order_index' => 'integer',
            'settings' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (QuizQuestion $question) {
            $question->marking ??= self::DEFAULT_MARKING[$question->type] ?? self::MARKING_MANUAL;
        });
    }

    public function quiz(): BelongsTo
    {
        return $this->belongsTo(Quiz::class);
    }

    public function options(): HasMany
    {
        return $this->hasMany(QuizQuestionOption::class, 'question_id')->orderBy('order_index');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(QuizAttemptAnswer::class, 'question_id');
    }

    public function needsHumanMarking(): bool
    {
        return $this->marking === self::MARKING_MANUAL;
    }
}
