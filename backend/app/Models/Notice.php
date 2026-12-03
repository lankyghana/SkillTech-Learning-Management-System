<?php

namespace App\Models;

use App\Models\Concerns\HasPublication;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A message from the administration to one student, to the students of one course, or to all
 * students. Different from an Announcement, which addresses a role or the whole platform.
 *
 * Plain text. A notice that was published, or that concerns payment or the account, is a
 * record: it is archived, never deleted.
 */
class Notice extends Model
{
    use HasPublication, HasUuids;

    public const AUDIENCE_STUDENT = 'student';

    public const AUDIENCE_COURSE = 'course';

    public const AUDIENCE_ALL_STUDENTS = 'all_students';

    public const AUDIENCES = [self::AUDIENCE_STUDENT, self::AUDIENCE_COURSE, self::AUDIENCE_ALL_STUDENTS];

    public const CATEGORIES = ['informational', 'academic', 'payment', 'account'];

    /** Categories whose notices must be kept. */
    public const PROTECTED_CATEGORIES = ['payment', 'account'];

    protected $fillable = [
        'title', 'body', 'category', 'audience', 'user_id', 'course_id', 'status',
        'publish_at', 'expires_at', 'published_at', 'unpublished_at', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'publish_at' => 'datetime',
            'expires_at' => 'datetime',
            'published_at' => 'datetime',
            'unpublished_at' => 'datetime',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** A notice that was ever live, or that concerns payment or the account, is kept. */
    public function isProtected(): bool
    {
        return $this->wasEverLive()
            || in_array($this->category, self::PROTECTED_CATEGORIES, true);
    }
}
