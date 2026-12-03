<?php

namespace App\Support\Admin;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Shared behaviour of the administrator list endpoints: paging, sorting and safe text search.
 */
final class Listing
{
    public const DEFAULT_PER_PAGE = 25;

    public const MAX_PER_PAGE = 100;

    /** The validation rules for the paging parameters every list accepts. */
    public static function pagingRules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:' . self::MAX_PER_PAGE],
        ];
    }

    /**
     * @param  list<string>  $columns  the sort keys this list allows
     */
    public static function sortRules(array $columns): array
    {
        return [
            'sort' => ['sometimes', 'string', Rule::in($columns)],
            'direction' => ['sometimes', 'string', Rule::in(['asc', 'desc'])],
        ];
    }

    public static function perPage(Request $request): int
    {
        return max(1, min((int) $request->query('per_page', self::DEFAULT_PER_PAGE), self::MAX_PER_PAGE));
    }

    /**
     * Pattern for a "contains" search. The escape character is "!", which both SQLite and MySQL
     * accept; use it with `whereRaw("column LIKE ? ESCAPE '!'", [...])` or {@see likeAny()}.
     */
    public static function like(string $term): string
    {
        $term = mb_substr(trim($term), 0, 100);

        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
    }

    /**
     * Adds "any of these columns contains the term" to a query builder.
     *
     * @param  \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder  $query
     * @param  list<string>  $columns
     */
    public static function likeAny($query, array $columns, string $term): void
    {
        $pattern = self::like($term);

        $query->where(function ($inner) use ($columns, $pattern) {
            foreach ($columns as $column) {
                $inner->orWhereRaw("{$column} LIKE ? ESCAPE '!'", [$pattern]);
            }
        });
    }

    /** The page as the flat paginator shape every admin list returns. */
    public static function respond(LengthAwarePaginator $page, string $resource, array $extra = []): array
    {
        return [
            'data' => $resource::collection($page->getCollection())->resolve(),
            'current_page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
            'from' => $page->firstItem(),
            'to' => $page->lastItem(),
        ] + $extra;
    }
}
