<?php

namespace App\Modules\Work\Infrastructure\Services;

use App\Modules\Work\Contracts\LiveComments;
use App\Modules\Work\Infrastructure\Persistence\Models\Comment;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

final class EloquentLiveComments implements LiveComments
{
    public function narrowToLive(EloquentBuilder|QueryBuilder $query, string $commentIdColumn): void
    {
        $live = Comment::query()->whereColumn('comments.id', $commentIdColumn);

        $query->where(fn (EloquentBuilder|QueryBuilder $shown) => $shown->whereNull($commentIdColumn)->orWhereExists($live->toBase()));
    }
}
