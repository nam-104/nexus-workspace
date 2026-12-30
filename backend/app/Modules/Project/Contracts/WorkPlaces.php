<?php

namespace App\Modules\Project\Contracts;

use App\Shared\Exceptions\BusinessException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;

/**
 * What the Project module tells other modules about the tasks and projects their records hang on: whether the caller of a
 * request sees one, and what their role lets them do there. The rules stay those of the tasks and projects themselves.
 * Runs inside a tenant context.
 */
interface WorkPlaces
{
    /**
     * The task, when the caller sees it (task.view).
     *
     * @throws ModelNotFoundException<Model> missing, deleted, of another tenant or of a deleted project (404)
     * @throws AuthorizationException out of the caller's scope (403)
     */
    public function task(Request $request, string $taskId): WorkPlace;

    /**
     * The project, when the caller sees it (project.view).
     *
     * @throws ModelNotFoundException<Model> missing, deleted or of another tenant (404)
     * @throws AuthorizationException out of the caller's scope (403)
     */
    public function project(Request $request, string $projectId): WorkPlace;

    /**
     * Narrows a query over records that may hang on a task to those of no task and those of tasks the caller sees
     * (task.view). A deleted task is judged as it was. The condition only removes rows.
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     * @param  string  $taskIdColumn  the task id column of the query, with its table (activities.task_id); null is no task
     */
    public function narrowToSeenTasks(Request $request, EloquentBuilder|QueryBuilder $query, string $taskIdColumn): void;

    /**
     * Narrows a query over records that hang on a task or a project to those whose place is there (not deleted, nor its
     * project) and seen by the caller: the task by task.view, a project itself by project.view. So a record stays when
     * task() or project() would give its place. The condition only removes rows.
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     * @param  string  $projectIdColumn  the project id column of the query, with its table; never null
     * @param  string  $taskIdColumn  the task id column of the query, with its table; null is the project itself
     */
    public function narrowToSeenPlaces(Request $request, EloquentBuilder|QueryBuilder $query, string $projectIdColumn, string $taskIdColumn): void;

    /**
     * narrowToSeenPlaces for a person named by id, as things are now. For a job, where there is no caller.
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     */
    public function narrowToPlacesSeenBy(string $userId, EloquentBuilder|QueryBuilder $query, string $projectIdColumn, string $taskIdColumn): void;

    /**
     * Whether the caller, who sees the project of the place, sees every task of it (task.view), whoever made it or has it:
     * those there are and those to come. False for who sees only their own.
     */
    public function seesEveryTask(Request $request, WorkPlace $place): bool;

    /**
     * The code and the title, as they are now, of the tasks named, deleted ones too. Ask only for tasks the caller was
     * found to see: this checks nothing. Ids of no task of the tenant are missing from the answer.
     *
     * @param  list<string>  $taskIds
     * @return array<string, array{code: string, title: string}> by task id
     */
    public function namesOfTasks(array $taskIds): array;

    /**
     * The code and the name of the projects named, under the same terms as namesOfTasks.
     *
     * @param  list<string>  $projectIds
     * @return array<string, array{code: string, name: string}> by project id
     */
    public function namesOfProjects(array $projectIds): array;

    /**
     * Whether the caller, who sees the place, may add something of their own to it. Not a VIEWER of the project, who only
     * looks, unless they own its workspace or may change every task (for a project: every project) of the tenant.
     */
    public function mayContribute(Request $request, WorkPlace $place): bool;

    /** Whether the caller runs the project of the place: its MANAGER, or an OWNER of its workspace. */
    public function manages(Request $request, WorkPlace $place): bool;

    /**
     * Those of the users named who can be addressed about the place: active members of the project, whatever their role,
     * and active OWNERs of its workspace. The others are missing from the answer, whatever the reason.
     *
     * @param  list<string>  $userIds
     * @return array<string, string> user id => tenant membership id
     */
    public function peopleAt(WorkPlace $place, array $userIds): array;

    /**
     * Those of peopleAt who see the place as things are now (task.view, or project.view for a project). For telling people
     * about it, where they are not the caller.
     *
     * @param  list<string>  $userIds
     * @return array<string, string> user id => tenant membership id
     */
    public function viewersAt(WorkPlace $place, array $userIds): array;

    /**
     * The users who follow any of the tasks named, all of one project and deleted ones too: who made it and who has it. Only
     * those who see it (task.view) as things are now; nobody when the project is deleted. For a job, where there is no caller.
     *
     * @param  list<string>  $taskIds
     * @param  list<string>  $alsoUserIds  more who follow them, such as who had them before, under the same condition
     * @return list<string>
     */
    public function followersOf(string $projectId, array $taskIds, array $alsoUserIds = []): array;

    /**
     * The tasks due on that day that are still work (not done, not cancelled, in a project that is not archived) and whose
     * assignee, an active member of the tenant, sees them (task.view) as things are now. For a command, where there is no caller.
     *
     * @param  string  $date  Y-m-d
     * @return list<array{project_id: string, task_id: string, user_id: string, membership_id: string}> of whom each task is
     */
    public function assignedTasksDueOn(string $date): array;

    /**
     * Holds the place as it is until the end of the caller's transaction: archiving or deleting the project, deleting the
     * task and changing the people of the project wait. Call it before locking a row of one's own.
     *
     * @throws ModelNotFoundException<Model> gone meanwhile (404)
     * @throws BusinessException the project is archived, so read-only (409 project_archived)
     */
    public function hold(WorkPlace $place): void;
}
