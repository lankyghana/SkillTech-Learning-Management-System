<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubmissionFile extends Model
{
    use HasUuids;

    protected $fillable = [
        'submission_id',
        'storage_path',
        'original_name',
        'mime_type',
        'file_size',
    ];

    /** Where a file is stored is never sent to clients. */
    protected $hidden = [
        'storage_path',
    ];

    protected $casts = [
        'file_size' => 'integer',
    ];

    public function submission(): BelongsTo
    {
        return $this->belongsTo(Submission::class);
    }
}
