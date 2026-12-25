<?php

namespace App\Shared\Database\Query;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * How one resource may be listed: which fields can be filtered and sorted (whitelists), and the default order
 * (docs/architecture/api-conventions.md, mục 4).
 *
 *     ?filter[status]=ACTIVE&sort=-created_at,name&page=2&per_page=50
 *
 * - A field outside a whitelist, a malformed parameter, a page or per_page that is not a positive integer: 422
 *   validation_failed (never silently ignored). per_page above MAX_PER_PAGE is cut down to it.
 * - Filters are equality on one value. Public names map to columns, so the client never names a column.
 * - The order always ends with the tie-breaker column, so pages do not overlap or skip rows when sort values repeat.
 * - A list that only grows is read with a cursor instead (paginateByCursor): newest first, no sort, no page, no total.
 */
final readonly class ListQuery
{
    public const DEFAULT_PER_PAGE = 20;

    public const MAX_PER_PAGE = 100;

    /** The time in a cursor, in UTC with all its digits. */
    private const CURSOR_TIME = 'Y-m-d H:i:s.uP';

    /**
     * @param  array<string, string>  $sortable  public name => column
     * @param  array<string, string>  $filterable  public name => column
     * @param  string  $defaultSort  in the same syntax as ?sort=, for example "-created_at"
     * @param  string  $tieBreaker  a unique column that ends every order
     */
    public function __construct(
        private array $sortable,
        private array $filterable = [],
        private string $defaultSort = '',
        private string $tieBreaker = 'id',
    ) {
        // Checked by the same rules as ?sort=, or every request without a sort would answer 422.
        try {
            $this->order($defaultSort);
        } catch (ValidationException $e) {
            throw new InvalidArgumentException("The default sort [{$defaultSort}] is invalid: ".$e->getMessage(), 0, $e);
        }
    }

    /**
     * Applies the filters and the order of the input (usually $request->query()) and returns one page.
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     * @param  array<array-key, mixed>  $input
     * @return LengthAwarePaginator<int, mixed>
     */
    public function paginate(EloquentBuilder|QueryBuilder $query, array $input): LengthAwarePaginator
    {
        $filters = $this->filters($input['filter'] ?? []);
        $order = $this->order($input['sort'] ?? $this->defaultSort);
        $perPage = $this->perPage($input['per_page'] ?? null);
        $page = $this->positiveInteger('page', $input['page'] ?? 1);

        $this->narrow($query, $filters, $order);

        return $query->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * One page of a list that only grows, newest first, after the cursor of the input (none: the newest). The order is the
     * time, then the tie-breaker, both descending, and the cursor holds the two of the last row: rows of the same time are
     * neither skipped nor repeated, and rows added meanwhile move nothing. An index on (…, time, tie-breaker) serves it.
     *
     * A cursor that paginateByCursor did not give, and `sort` or `page`, are 422.
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     * @param  array<array-key, mixed>  $input
     * @param  string  $timeColumn  a column that is never null
     */
    public function paginateByCursor(EloquentBuilder|QueryBuilder $query, array $input, string $timeColumn): CursorPage
    {
        $filters = $this->filters($input['filter'] ?? []);
        foreach (['sort', 'page'] as $field) {
            if (array_key_exists($field, $input)) {
                $this->fail($field, "This list takes no {$field}: it is read newest first, with a cursor.");
            }
        }
        $perPage = $this->perPage($input['per_page'] ?? null);

        foreach ($filters as $column => $value) {
            $query->where($column, '=', $value);
        }
        if (array_key_exists('cursor', $input)) {
            $query->whereRowValues([$timeColumn, $this->tieBreaker], '<', $this->after($input['cursor']));
        }
        $rows = array_values($query->orderByDesc($timeColumn)->orderByDesc($this->tieBreaker)->limit($perPage + 1)->get()->all());

        $more = count($rows) > $perPage;
        $rows = array_slice($rows, 0, $perPage);
        $last = $more ? $rows[$perPage - 1] : null;

        return new CursorPage($rows, $perPage, $last === null ? null : $this->cursor(
            $last->{Str::afterLast($timeColumn, '.')}, (string) $last->{Str::afterLast($this->tieBreaker, '.')},
        ));
    }

    private function cursor(DateTimeInterface|string $time, string $id): string
    {
        $time = is_string($time) ? new DateTimeImmutable($time) : DateTimeImmutable::createFromInterface($time);
        $text = $time->setTimezone(new DateTimeZone('UTC'))->format(self::CURSOR_TIME).'|'.$id;

        return rtrim(strtr(base64_encode($text), '+/', '-_'), '=');
    }

    /** @return array{string, string} the time and the id a cursor holds */
    private function after(mixed $cursor): array
    {
        $text = is_string($cursor) && strlen($cursor) <= 200 && preg_match('/^[A-Za-z0-9_-]+$/D', $cursor) === 1
            ? base64_decode(strtr($cursor, '-_', '+/'), true) : false;
        if ($text !== false && preg_match('/^([1-9][0-9]{3}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}\+00:00)\|([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$/D', $text, $found) === 1) {
            // Written back the same: a day or hour that does not exist would roll over into another.
            $time = DateTimeImmutable::createFromFormat(self::CURSOR_TIME, $found[1]);
            if ($time !== false && $time->format(self::CURSOR_TIME) === $found[1]) {
                return [$found[1], $found[2]];
            }
        }

        $this->fail('cursor', 'The cursor is not one this list gave. Start again without it.');
    }

    /**
     * Applies the filters and the order of the input, as paginate() does, but returns the whole query: for a read that is
     * not a page (an export). `page` and `per_page` of the input are not looked at.
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     * @param  array<array-key, mixed>  $input
     */
    public function apply(EloquentBuilder|QueryBuilder $query, array $input): void
    {
        $this->narrow($query, $this->filters($input['filter'] ?? []), $this->order($input['sort'] ?? $this->defaultSort));
    }

    /**
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     * @param  array<string, string>  $filters
     * @param  array<string, 'asc'|'desc'>  $order
     */
    private function narrow(EloquentBuilder|QueryBuilder $query, array $filters, array $order): void
    {
        foreach ($filters as $column => $value) {
            $query->where($column, '=', $value);
        }
        foreach ($order as $column => $direction) {
            $query->orderBy($column, $direction);
        }
        if (! array_key_exists($this->tieBreaker, $order)) {
            $query->orderBy($this->tieBreaker);
        }
    }

    /**
     * @return array<string, string> column => value
     */
    private function filters(mixed $filter): array
    {
        if (! is_array($filter)) {
            $this->fail('filter', 'The filter must look like filter[field]=value.');
        }

        $applied = [];
        foreach ($filter as $name => $value) {
            if (! is_string($name) || ! array_key_exists($name, $this->filterable)) {
                $this->fail('filter', "Filtering by [{$name}] is not allowed. Allowed: ".$this->allowed($this->filterable).'.');
            }
            if (! is_string($value) && ! is_int($value)) {
                $this->fail("filter.{$name}", 'A filter takes exactly one value.');
            }
            $applied[$this->filterable[$name]] = (string) $value;
        }

        return $applied;
    }

    /**
     * @return array<string, 'asc'|'desc'> column => direction, in order
     */
    private function order(mixed $sort): array
    {
        if (! is_string($sort)) {
            $this->fail('sort', 'The sort must be a comma-separated list of fields, "-" in front for descending.');
        }

        $order = [];
        foreach ($sort === '' ? [] : explode(',', $sort) as $part) {
            $name = ltrim($part, '-');
            if (! array_key_exists($name, $this->sortable) || strlen($part) - strlen($name) > 1) {
                $this->fail('sort', "Sorting by [{$part}] is not allowed. Allowed: ".$this->allowed($this->sortable).'.');
            }

            $column = $this->sortable[$name];
            if (array_key_exists($column, $order)) {
                $this->fail('sort', "The field [{$name}] is listed twice.");
            }
            $order[$column] = str_starts_with($part, '-') ? 'desc' : 'asc';
        }

        return $order;
    }

    private function perPage(mixed $value): int
    {
        return $value === null ? self::DEFAULT_PER_PAGE : min($this->positiveInteger('per_page', $value), self::MAX_PER_PAGE);
    }

    private function positiveInteger(string $field, mixed $value): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,8}$/', $value) === 1) {
            return (int) $value;
        }

        $this->fail($field, "The {$field} must be a positive whole number.");
    }

    /**
     * @param  array<string, string>  $whitelist
     */
    private function allowed(array $whitelist): string
    {
        return $whitelist === [] ? 'none' : implode(', ', array_keys($whitelist));
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
