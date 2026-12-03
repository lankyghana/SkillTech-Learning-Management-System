<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

/**
 * Where code that reads enrolments learns about withdrawal.
 *
 * A withdrawn enrolment is kept (with its payments and work) but gives no access. Every place
 * that lets a student see or use their enrolments goes through here, so withdrawal is honoured
 * in one way. `supported()` lets payment and access code deployed before the status migration
 * keep working: without the column nothing can be withdrawn.
 */
final class EnrollmentStatus
{
    public const WITHDRAWN = 'withdrawn';

    public static function supported(): bool
    {
        static $supported = null;

        return $supported ??= Schema::hasColumn('enrollments', 'status');
    }

    /**
     * Leave out withdrawn enrolments.
     *
     * @param  \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     */
    public static function exceptWithdrawn($query, string $table = 'enrollments')
    {
        return self::supported() ? $query->where("{$table}.status", '<>', self::WITHDRAWN) : $query;
    }

    /** Whether a row from the enrolments table (or an Enrollment model) is withdrawn. */
    public static function isWithdrawn(?object $enrollment): bool
    {
        return $enrollment !== null && ($enrollment->status ?? null) === self::WITHDRAWN;
    }
}
