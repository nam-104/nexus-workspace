<?php

namespace App\Modules\Work\Infrastructure\Services;

use App\Modules\Project\Contracts\WorkPlace;
use App\Modules\Project\Contracts\WorkPlaces;
use App\Modules\Work\Infrastructure\Persistence\Models\Activity;
use App\Shared\Contracts\MemberProfiles;
use App\Shared\Database\Query\CursorPage;
use App\Shared\Database\Query\ListQuery;
use Illuminate\Http\Request;

/**
 * How activities are read for the API, newest first: those of a task are all its rows, the comments on it too; those of a
 * project leave out the rows of each task of an action on many (batch_id), and the rows of tasks the caller does not see.
 * The names of a page are read in one statement each: who did it and the people the values name by id, and the tasks of
 * the rows. The ids of people are shown in lower case, as `people` has them, however they were typed. A task is named
 * only on rows the query kept, so only to who sees it.
 * Runs inside the tenant context.
 */
final class ActivityReader
{
    /** The kinds of subject by the name the API gives them. */
    public const SUBJECTS = [
        'project' => 'project', 'column' => 'project_column', 'label' => 'project_label',
        'sprint' => 'sprint', 'task' => 'task', 'comment' => 'comment', 'attachment' => 'attachment',
    ];

    /** The fields of old_values and new_values that hold a user id. */
    private const PEOPLE = ['user_id', 'assignee_id', 'manager_user_id', 'created_by'];

    public function __construct(
        private readonly WorkPlaces $places,
        private readonly MemberProfiles $profiles,
    ) {}

    /**
     * Whether the caller sees the place has been checked.
     *
     * @param  array<array-key, mixed>  $input  filter[subject], already checked against SUBJECTS, per_page and cursor
     */
    public function page(Request $request, WorkPlace $place, array $input): CursorPage
    {
        $query = Activity::query()->where('activities.project_id', $place->projectId);
        if ($place->taskId !== null) {
            $query->where('activities.task_id', $place->taskId);
        } else {
            $query->whereNull('activities.batch_id');
            $this->places->narrowToSeenTasks($request, $query, 'activities.task_id');
        }
        if (isset($input['filter']['subject'])) {
            $input['filter']['subject'] = self::SUBJECTS[$input['filter']['subject']];
        }

        $page = (new ListQuery(sortable: [], filterable: ['subject' => 'activities.subject_type'], tieBreaker: 'activities.id'))
            ->paginateByCursor($query, $input, 'activities.occurred_at');

        /** @var list<Activity> $activities */
        $activities = $page->items;
        $this->name($activities);
        $this->nameTasks($activities);

        return $page;
    }

    /** @param  list<Activity>  $activities */
    private function nameTasks(array $activities): void
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (Activity $activity): ?string => $activity->task_id, $activities))));
        $tasks = $this->places->namesOfTasks($ids);
        foreach ($activities as $activity) {
            $task = $tasks[$activity->task_id ?? ''] ?? null;
            $activity->task = $task === null ? null : ['id' => (string) $activity->task_id] + $task;
        }
    }

    /** @param  list<Activity>  $activities */
    private function name(array $activities): void
    {
        $named = [];
        foreach ($activities as $activity) {
            foreach (['old_values', 'new_values'] as $side) {
                $values = $activity->{$side};
                foreach (self::PEOPLE as $field) {
                    if (is_string($values[$field] ?? null)) {
                        $values[$field] = strtolower($values[$field]);
                        $named[$activity->id][$values[$field]] = true;
                    }
                }
                // For this answer only: rows are never written again.
                $activity->{$side} = $values;
            }
        }
        $ids = array_keys(array_merge(...array_values($named), ...array_map(
            fn (Activity $activity): array => $activity->actor_id === null ? [] : [$activity->actor_id => true],
            $activities,
        )));
        $profiles = $ids === [] ? [] : $this->profiles->profiles($ids);
        foreach ($activities as $activity) {
            $activity->actorName = $profiles[$activity->actor_id ?? '']['full_name'] ?? null;
            $activity->people = array_values(array_map(
                fn (string $id): array => ['id' => $id, 'full_name' => $profiles[$id]['full_name']],
                array_filter(array_keys($named[$activity->id] ?? []), fn (string $id): bool => isset($profiles[$id])),
            ));
        }
    }
}
