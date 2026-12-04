<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An intake of learners for a period (SRS ADM-040, ADM-041; #17). Cohorts are archived, never
 * deleted: enrolments and announcements that point at a cohort refuse the delete.
 */
class Cohort extends Model
{
    use HasUuids;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_ACTIVE, self::STATUS_ARCHIVED];

    protected $fillable = [
        'code',
        'name',
        'description',
        'starts_on',
        'ends_on',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'archived_at' => 'datetime',
        ];
    }

    /** Courses offered in this cohort. Attach with ['created_at' => now()]. */
    public function courses(): BelongsToMany
    {
        return $this->belongsToMany(Course::class, 'cohort_course')->withPivot('created_at');
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    public function announcements(): HasMany
    {
        return $this->hasMany(Announcement::class);
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('status', self::STATUS_ACTIVE);
    }

    public function archive(): void
    {
        $this->forceFill(['status' => self::STATUS_ARCHIVED, 'archived_at' => now()])->save();
    }
}
