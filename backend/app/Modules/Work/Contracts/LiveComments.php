<?php

namespace App\Modules\Work\Contracts;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/** What the Work module tells other modules about the comments their records point at. Runs inside a tenant context. */
interface LiveComments
{
    /**
     * Narrows a query over records that may point at a comment to those that point at none and those whose comment is not
     * deleted. Says nothing about who may read it. The condition only removes rows.
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     * @param  string  $commentIdColumn  the comment id column of the query, with its table; null is no comment
     */
    public function narrowToLive(EloquentBuilder|QueryBuilder $query, string $commentIdColumn): void;
}
