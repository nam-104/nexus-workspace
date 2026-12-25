<?php

namespace App\Modules\Project\Events;

/** The tasks an action on something else changed (a sprint completed, a member gone), all in the same way. */
final readonly class TasksChanged
{
    /**
     * @param  string  $action  what it was for each task: task.updated or task.moved
     * @param  list<string>  $ids
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public function __construct(public string $action, public array $ids, public array $old, public array $new) {}
}
