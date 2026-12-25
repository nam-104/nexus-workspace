<?php

namespace App\Shared\Database\Query;

/** One page of a list read with a cursor: the rows, and the cursor of the page after it (null: this is the last one). */
final readonly class CursorPage
{
    /** @param  list<mixed>  $items */
    public function __construct(public array $items, public int $perPage, public ?string $nextCursor) {}
}
