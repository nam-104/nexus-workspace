<?php

namespace App\Modules\Project\Application;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

/**
 * filter[q] of the workspace and project lists: one text looked for in the code and the name, whatever the letter case.
 * It only narrows the query, which the scope has already narrowed. ILIKE is not LEAKPROOF, so under RLS no index serves
 * it: it reads the rows the scope leaves (as TaskSearch does, on far fewer rows).
 */
final class CodeNameSearch
{
    /** The rules of a search text; PostgreSQL cannot hold a NUL. */
    public const RULES = ['nullable', 'string', 'max:100', 'not_regex:/\x00/'];

    /**
     * Checks filter[q], narrows the query by it and returns the query string without it, for ListQuery.
     *
     * @param  Builder<*>  $query
     * @return array<array-key, mixed>
     */
    public static function apply(Builder $query, Request $request): array
    {
        $input = $request->query();
        Validator::make($input, ['filter.q' => self::RULES])->validate();

        $text = trim((string) Arr::get($input, 'filter.q'));
        Arr::forget($input, 'filter.q');

        if ($text !== '') {
            // % and _ and the escape character of LIKE are plain characters in a search, not wildcards.
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $text).'%';
            $query->where(fn (Builder $match) => $match->where('code', 'ilike', $like)->orWhere('name', 'ilike', $like));
        }

        return $input;
    }
}
