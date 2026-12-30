<?php

namespace App\Modules\Notification\Presentation\Http\Resources;

use App\Modules\Notification\Infrastructure\Persistence\Models\Notification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** One notification as the API shows it, read by NotificationReader. */
class NotificationResource extends JsonResource
{
    /**
     * @return array{id: string, type: string, project_id: string, project: array{id: string, code: string, name: string}|null, task: array{id: string, code: string, title: string}|null, comment_id: string|null, due_date: string|null, actor: array{id: string, full_name: string|null}|null, read_at: string|null, created_at: string}
     */
    public function toArray(Request $request): array
    {
        /** @var Notification $notification */
        $notification = $this->resource;

        return [
            'id' => $notification->id,
            'type' => $notification->type->value,
            'project_id' => $notification->project_id,
            'project' => $notification->project,
            'task' => $notification->task,
            'comment_id' => $notification->comment_id,
            'due_date' => $notification->due_date?->toDateString(),
            'actor' => $notification->actor_id === null ? null : ['id' => $notification->actor_id, 'full_name' => $notification->actorName],
            'read_at' => $notification->read_at?->toIso8601String(),
            'created_at' => $notification->created_at->toIso8601String(),
        ];
    }
}
