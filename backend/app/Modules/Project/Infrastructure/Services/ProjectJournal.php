<?php

namespace App\Modules\Project\Infrastructure\Services;

use App\Modules\Project\Events\ProjectActivityRecorded;
use App\Modules\Project\Events\TasksChanged;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Http\Middleware\RequireHumanUser;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Records what was done in a project, for both who reads it: the audit log, and by an event the other modules (the
 * activities people of the project see). Every use case that changes something of a project calls it, once per action and
 * inside its transaction; none writes to the audit log about a project by itself.
 */
final class ProjectJournal
{
    /** Long texts people write: the audit log keeps them, the event only tells that they changed. */
    private const array TEXTS = ['description', 'goal'];

    public function __construct(private readonly AuditLogger $audit, private readonly Request $request) {}

    /**
     * @param  string  $action  kind of subject, dot, what happened: sprint.completed
     * @param  array<string, mixed>  $old  what changed, before (field => value)
     * @param  array<string, mixed>  $new  what changed, after (field => value)
     * @param  array<string, mixed>  $about  names for the readers of the event only, as what they name can be renamed or deleted later
     * @param  TasksChanged|null  $tasks  the live tasks that changed along with it, for the event only
     */
    public function record(string $action, string $projectId, string $subjectId, array $old = [], array $new = [], array $about = [], ?TasksChanged $tasks = null): void
    {
        $type = Str::before($action, '.');
        $this->audit->record($action, $type, $subjectId, $old, $new);

        foreach (self::TEXTS as $field) {
            if (array_key_exists($field, $old) && array_key_exists($field, $new)) {
                $about["{$field}_changed"] = true;
            }
            unset($old[$field], $new[$field]);
        }
        unset($old['project_id'], $new['project_id']);

        event(new ProjectActivityRecorded($action, $projectId, $type, $subjectId, RequireHumanUser::personId($this->request), $old, [...$about, ...$new], $tasks));
    }
}
