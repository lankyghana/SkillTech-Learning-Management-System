<?php

namespace App\Support\Admin;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Filters, search and sorting the notice and announcement lists have in common. */
final class PublicationListing
{
    public const SORTS = ['created_at', 'publish_at', 'expires_at', 'title', 'status'];

    public const STATUSES = ['draft', 'published', 'unpublished', 'resolved', 'archived'];

    public const PHASES = ['draft', 'scheduled', 'live', 'expired', 'unpublished', 'resolved', 'archived'];

    /** @param  list<string>  $audiences */
    public static function rules(array $audiences): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            // `status` is what an administrator decided; `phase` is what recipients would experience now.
            'status' => ['sometimes', Rule::in(self::STATUSES)],
            'phase' => ['sometimes', Rule::in(self::PHASES)],
            'audience' => ['sometimes', Rule::in($audiences)],
            'course_id' => ['sometimes', 'uuid'],
        ] + Listing::pagingRules() + Listing::sortRules(self::SORTS);
    }

    /** @param  list<string>  $searchColumns  columns of the listed table that the search reads */
    public static function apply(Builder $query, Request $request, array $searchColumns): Builder
    {
        $table = $query->getModel()->getTable();

        if ($request->filled('search')) {
            Listing::likeAny($query, array_map(fn (string $column) => "{$table}.{$column}", $searchColumns), (string) $request->query('search'));
        }
        if ($request->filled('status')) {
            $query->where("{$table}.status", $request->query('status'));
        }
        if ($request->filled('phase')) {
            $query->inPhase((string) $request->query('phase'));
        }
        if ($request->filled('audience')) {
            $query->where("{$table}.audience", $request->query('audience'));
        }
        if ($request->filled('course_id')) {
            $query->where("{$table}.course_id", $request->query('course_id'));
        }

        return $query
            ->orderBy("{$table}." . $request->query('sort', 'created_at'), $request->query('direction', 'desc'))
            ->orderBy("{$table}.id");
    }
}
