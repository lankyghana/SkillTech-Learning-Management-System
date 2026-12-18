<?php

namespace App\Support;

/**
 * Which course fields an instructor may change (#67). Everything that decides what a student
 * pays, when the course runs, or whether it is on sale stays with administrators.
 */
class CourseFields
{
    /** The teaching content of the course: what it is called, what it covers, its picture. */
    public const INSTRUCTOR_EDITABLE = ['title', 'description', 'short_description', 'thumbnail', 'thumbnail_url', 'thumbnail_path'];

    /** Price, currency, schedule and publication. */
    public const ADMIN_ONLY = ['price', 'price_minor', 'is_free', 'currency', 'start_date', 'end_date', 'duration_weeks', 'status', 'published'];

    /**
     * Administrator-only fields present in a request.
     *
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    public static function adminOnlyIn(array $input): array
    {
        return array_values(array_intersect(self::ADMIN_ONLY, array_keys($input)));
    }
}
