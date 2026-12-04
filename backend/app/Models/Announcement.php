<?php

namespace App\Models;

use App\Models\Concerns\HasPublication;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A broadcast: to everyone, to all students, to all instructors, or to one course. Different from
 * a Notice, which is addressed to individual students. Plain text. Never deleted through the
 * API: it is unpublished or archived.
 */
class Announcement extends Model
{
    use HasPublication, HasUuids;

    public const AUDIENCE_PLATFORM = 'platform';

    public const AUDIENCE_STUDENTS = 'students';

    public const AUDIENCE_INSTRUCTORS = 'instructors';

    public const AUDIENCE_COURSE = 'course';

    /**
     * One cohort (cohort_id set). The column and relationship exist from #17; the value is kept
     * out of AUDIENCES until the feed shows cohort announcements to that cohort's students (#40).
     */
    public const AUDIENCE_COHORT = 'cohort';

    public const AUDIENCES = [
        self::AUDIENCE_PLATFORM, self::AUDIENCE_STUDENTS, self::AUDIENCE_INSTRUCTORS, self::AUDIENCE_COURSE,
    ];

    protected $fillable = [
        'title', 'content', 'audience', 'course_id', 'cohort_id', 'author_id', 'status',
        'publish_at', 'expires_at', 'published_at', 'unpublished_at',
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

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function cohort(): BelongsTo
    {
        return $this->belongsTo(Cohort::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
