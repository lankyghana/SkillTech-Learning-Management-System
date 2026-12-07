<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An answer option for a choice question (#19). is_correct is hidden by default: the API must
 * not send it to students before the quiz's results are released.
 */
class QuizQuestionOption extends Model
{
    use HasUuids;

    protected $fillable = ['question_id', 'label', 'is_correct', 'order_index'];

    protected $hidden = ['is_correct'];

    protected function casts(): array
    {
        return ['is_correct' => 'boolean', 'order_index' => 'integer'];
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(QuizQuestion::class, 'question_id');
    }
}
