<?php

namespace App\Modules\Project\Infrastructure\Services;

use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The first cards of every column of a board, and how many each column holds, in two statements (and one for the labels)
 * whatever the number of columns. The places are worked out first and the cards read by id after: joined in one
 * statement, a planner that takes a large project for a small one works the places out again for every task.
 */
final class BoardReader
{
    /** The cards of a column that come with the board; the rest are read a page at a time through the task list. */
    public const CARDS = 50;

    public function __construct(private readonly TaskReader $reader) {}

    /**
     * @param  Builder<Task>  $matching  the tasks of one project that the caller sees and asks for (from TaskReader)
     * @return Collection<int, Task> in the order of their column, each with column_total: the matching tasks of its column
     */
    public function cards(Builder $matching): Collection
    {
        $ranked = $matching->reorder()
            ->select('tasks.id')
            ->selectRaw('row_number() OVER (PARTITION BY tasks.column_id ORDER BY tasks.position, tasks.id) AS place')
            ->selectRaw('count(*) OVER (PARTITION BY tasks.column_id) AS column_total')
            ->toBase();

        $totals = $matching->getQuery()->newQuery()
            ->fromSub($ranked, 'ranked')
            ->where('ranked.place', '<=', self::CARDS)
            ->pluck('ranked.column_total', 'ranked.id')
            ->all();

        return $this->reader->query()
            ->whereIn('tasks.id', array_keys($totals))
            ->orderBy('tasks.position')
            ->orderBy('tasks.id')
            ->get()
            ->each(fn (Task $task) => $task->setAttribute('column_total', $totals[$task->id]));
    }
}
