<?php

namespace App\Shared\Database\Query;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The body of a list endpoint: { "data": [...], "meta": { "current_page", "per_page", "total" } }
 * (docs/architecture/api-conventions.md, mục 4). Every item goes through the resource's API Resource class.
 */
final class ListResponse
{
    /**
     * @param  LengthAwarePaginator<array-key, mixed>  $page
     * @param  class-string<JsonResource>  $resource
     * @return array{data: list<mixed>, meta: array{current_page: int, per_page: int, total: int}}
     */
    public static function of(LengthAwarePaginator $page, string $resource): array
    {
        $data = [];
        foreach ($page->items() as $item) {
            $data[] = (new $resource($item))->resolve();
        }

        return [
            'data' => $data,
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ];
    }
}
