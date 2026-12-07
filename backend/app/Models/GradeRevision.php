<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** A saved version of a grade (#19). Written by Grade on every change; never edited or deleted. */
class GradeRevision extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['grade_id', 'score', 'max_score', 'feedback', 'released_at', 'changed_by'];

    protected function casts(): array
    {
        return ['score' => 'decimal:2', 'max_score' => 'decimal:2', 'released_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Grade revisions cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Grade revisions cannot be deleted.'));
    }

    public function grade(): BelongsTo
    {
        return $this->belongsTo(Grade::class);
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
