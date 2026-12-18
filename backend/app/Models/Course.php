<?php

namespace App\Models;

use App\Support\Currency;
use App\Support\RichText;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Course extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'title',
        'slug',
        'description',
        'short_description',
        'instructor_id',
        'price',
        'price_minor',
        'currency',
        'duration_weeks',
        'duration_value',
        'duration_unit',
        'thumbnail_url',
        'banner_url',
        'thumbnail_path',
        'banner_path',
        'status',
        'published',
        'is_free',
        'enrollment_count',
        'max_students',
        'start_date',
        'end_date',
    ];

    /**
     * Route binding: allow lookup by slug or UUID.
     */
    public function resolveRouteBinding($value, $field = null)
    {
        if ($field === null) {
            // Try slug first, then fallback to id (UUID)
            return $this->where('slug', $value)->orWhere('id', $value)->firstOrFail();
        }

        return parent::resolveRouteBinding($value, $field);
    }

    protected $casts = [
        'price' => 'decimal:2',
        'price_minor' => 'integer',
        'published' => 'boolean',
        'is_free' => 'boolean',
        'duration_value' => 'integer',
        'start_date' => 'datetime',
        'end_date' => 'datetime',
    ];

    /**
     * Descriptions are rich text. Whatever way one is saved, it is reduced to the allowed tags first,
     * so a script cannot be stored and then shown to students. See App\Support\RichText.
     */
    public function setDescriptionAttribute($value): void
    {
        $this->attributes['description'] = RichText::sanitize($value === null ? null : (string) $value);
    }

    public function getThumbnailUrlAttribute($value): ?string
    {
        $path = (string) ($this->attributes['thumbnail_path'] ?? '');
        if ($path !== '') {
            return asset('storage/' . ltrim($path, '/'));
        }

        return $this->normalizeLegacyMediaUrl($value);
    }

    public function getBannerUrlAttribute($value): ?string
    {
        $path = (string) ($this->attributes['banner_path'] ?? '');
        if ($path !== '') {
            return asset('storage/' . ltrim($path, '/'));
        }

        return $this->normalizeLegacyMediaUrl($value);
    }

    private function normalizeLegacyMediaUrl($value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $raw = trim($value);
        if ($raw === '') {
            return null;
        }

        if (Str::startsWith($raw, ['http://', 'https://', 'data:', 'blob:'])) {
            return $raw;
        }

        $raw = ltrim($raw, '/');

        if (Str::startsWith($raw, ['storage/', 'app/'])) {
            return asset($raw);
        }

        if (Str::startsWith($raw, 'uploads/')) {
            return asset('storage/' . $raw);
        }

        // Fall back to treating it as a public/ relative asset.
        return asset($raw);
    }

    /**
     * The address a course is served at. Two courses may share a title (a new run of the same
     * course), but the slug is unique, so a title already in use gets -2, -3 and so on. A title with
     * no letters or digits to build a slug from falls back to "course".
     */
    public static function uniqueSlug(string $title): string
    {
        $base = Str::limit(Str::slug($title), 240, '') ?: 'course';
        $slug = $base;

        for ($suffix = 2; static::query()->where('slug', $slug)->exists(); $suffix++) {
            $slug = $base . '-' . $suffix;
        }

        return $slug;
    }

    protected static function boot()
    {
        parent::boot();
        static::creating(function ($course) {
            if (! $course->slug) {
                $course->slug = static::uniqueSlug((string) $course->title);
            }
        });

        // An instructor who creates a course leads it from that day (#37), the same rule the
        // #17 backfill applied to existing courses. Without this row the creator would have no
        // access, because instructor access comes only from current assignments.
        static::created(function (Course $course) {
            if (! $course->instructor_id) {
                return;
            }

            $creator = User::query()->find($course->instructor_id);
            if (! $creator?->isInstructor()) {
                return;
            }

            CourseInstructor::query()->create([
                'course_id' => $course->getKey(),
                'instructor_id' => $creator->getKey(),
                'role' => CourseInstructor::ROLE_LEAD,
                'starts_on' => now()->toDateString(),
            ]);
        });

        // The public settings endpoint caches the currencies courses use. Cleared after the commit,
        // so a request in between cannot cache the old list again, and a rollback clears nothing.
        static::created(function () {
            DB::afterCommit(fn () => Currency::forgetCourseCurrencies());
        });
        static::updated(function (Course $course) {
            if ($course->wasChanged('currency')) {
                DB::afterCommit(fn () => Currency::forgetCourseCurrencies());
            }
        });
        static::deleted(function () {
            DB::afterCommit(fn () => Currency::forgetCourseCurrencies());
        });
    }

    public function scopePublished($query)
    {
        return $query->where('published', true);
    }

    public function instructor()
    {
        return $this->belongsTo(User::class, 'instructor_id');
    }

    public function modules()
    {
        return $this->hasMany(CourseModule::class)->orderBy('order_index');
    }

    public function enrollments()
    {
        return $this->hasMany(Enrollment::class);
    }

    public function assignments()
    {
        return $this->hasMany(Assignment::class);
    }

    /** The course's quizzes (#19). */
    public function quizzes()
    {
        return $this->hasMany(Quiz::class);
    }

    /** Cohorts this course runs in (#17). Attach with ['created_at' => now()]. */
    public function cohorts()
    {
        return $this->belongsToMany(Cohort::class, 'cohort_course')->withPivot('created_at');
    }

    /** Every instructor assignment, past and present (#17). */
    public function instructorAssignments()
    {
        return $this->hasMany(CourseInstructor::class);
    }

    /** Instructors assigned to this course today, with role and period on the pivot (#17). */
    public function currentInstructors()
    {
        $today = now()->toDateString();

        return $this->belongsToMany(User::class, 'course_instructors', 'course_id', 'instructor_id')
            ->withPivot(['id', 'role', 'starts_on', 'ends_on'])
            ->wherePivot('starts_on', '<=', $today)
            ->where(fn ($query) => $query->whereNull('course_instructors.ends_on')
                ->orWhere('course_instructors.ends_on', '>=', $today));
    }
}
