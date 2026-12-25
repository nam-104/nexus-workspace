<?php

namespace App\Modules\Work\Presentation\Http\Resources;

use App\Modules\Work\Infrastructure\Persistence\Models\Activity;
use App\Modules\Work\Infrastructure\Services\ActivityReader;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** One activity as the API shows it. */
class ActivityResource extends JsonResource
{
    /**
     * @return array{id: string, action: string, subject: array{type: string, id: string}, task_id: string|null, task: array{id: string, code: string, title: string}|null, actor: array{id: string, full_name: string|null}|null, old: array<string, mixed>|null, new: array<string, mixed>|null, people: list<array{id: string, full_name: string}>, occurred_at: string}
     */
    public function toArray(Request $request): array
    {
        /** @var Activity $activity */
        $activity = $this->resource;

        return [
            'id' => $activity->id,
            'action' => $activity->action,
            'subject' => ['type' => (string) array_search($activity->subject_type, ActivityReader::SUBJECTS, true), 'id' => $activity->subject_id],
            'task_id' => $activity->task_id,
            'task' => $activity->task,
            'actor' => $activity->actor_id === null ? null : ['id' => $activity->actor_id, 'full_name' => $activity->actorName],
            'old' => $activity->old_values,
            'new' => $activity->new_values,
            'people' => $activity->people,
            'occurred_at' => $activity->occurred_at->toIso8601String(),
        ];
    }
}
