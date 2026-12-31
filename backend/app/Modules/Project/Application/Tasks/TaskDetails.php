<?php

namespace App\Modules\Project\Application\Tasks;

use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Project\Infrastructure\Services\MemberNames;
use Illuminate\Http\Request;

/**
 * What an answer says of a task besides its row: the name of the person it is given to (never their e-mail address) and
 * what the caller may do with it. A fixed number of statements, however many tasks.
 */
final class TaskDetails
{
    public function __construct(
        private readonly MemberNames $names,
        private readonly TaskAccess $access,
    ) {}

    /** @param  array<array-key, Task>  $tasks  as TaskReader reads them */
    public function tell(Request $request, array $tasks): void
    {
        $names = $this->names->of(array_unique(array_filter(array_map(fn (Task $task) => $task->assignee_id, $tasks), is_string(...))));
        foreach ($tasks as $task) {
            $task->assigneeName = $task->assignee_id === null ? null : $names[$task->assignee_id] ?? null;
        }

        $this->access->tell($request, $tasks);
    }
}
