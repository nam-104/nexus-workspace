<?php

namespace App\Modules\Project\Contracts;

/**
 * What something of another module (a comment, an activity, a file) hangs on: a task, or a project itself (taskId null).
 * Got from WorkPlaces, which has checked that the caller sees it.
 */
final readonly class WorkPlace
{
    public function __construct(public string $projectId, public ?string $taskId = null) {}
}
