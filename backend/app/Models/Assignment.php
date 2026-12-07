<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Assignment extends Model
{
    use HasFactory, HasUuids;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_PUBLISHED, self::STATUS_CLOSED, self::STATUS_ARCHIVED];

    public const SUBMISSION_TEXT = 'text';

    public const SUBMISSION_FILE = 'file';

    public const SUBMISSION_TEXT_AND_FILE = 'text_and_file';

    public const SUBMISSION_TYPES = [self::SUBMISSION_TEXT, self::SUBMISSION_FILE, self::SUBMISSION_TEXT_AND_FILE];

    protected $fillable = [
        'course_id',
        'title',
        'instructions',
        'attachment_url',
        'max_marks',
        'status',
        'opens_at',
        'due_at',
        'submission_type',
        'allow_late',
        'allow_resubmission',
        'allowed_file_types',
        'max_file_kb',
        'created_by',
    ];

    protected $casts = [
        'due_at' => 'datetime',
        'opens_at' => 'datetime',
        'published_at' => 'datetime',
        'closed_at' => 'datetime',
        'max_marks' => 'decimal:2',
        'allow_late' => 'boolean',
        'allow_resubmission' => 'boolean',
        'allowed_file_types' => 'array',
        'max_file_kb' => 'integer',
    ];

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(Submission::class);
    }

    /** Assignments students can see (#19). */
    public function scopePublished($query)
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    /** Whether a student may submit now: published, opened, and before the deadline unless late work is allowed. */
    public function acceptsSubmissions(?\Carbon\CarbonInterface $now = null): bool
    {
        $now ??= now();

        return $this->status === self::STATUS_PUBLISHED
            && ($this->opens_at === null || $this->opens_at->lte($now))
            && ($this->allow_late || ! $this->isPastDeadline($now));
    }

    public function isPastDeadline(?\Carbon\CarbonInterface $now = null): bool
    {
        return $this->due_at !== null && $this->due_at->lt($now ?? now());
    }
}
