<?php

namespace App\Modules\Project\Presentation\Http\Resources;

use App\Modules\Project\Infrastructure\Persistence\Models\Sprint;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A sprint of a project. Its first and last day are days (YYYY-MM-DD), not moments.
 *
 * @property Sprint $resource
 */
class SprintResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $sprint = $this->resource;

        return [
            'id' => $sprint->id,
            'project_id' => $sprint->project_id,
            'name' => $sprint->name,
            'goal' => $sprint->goal,
            'start_date' => $sprint->start_date->toDateString(),
            'end_date' => $sprint->end_date->toDateString(),
            'status' => $sprint->status,
            'started_at' => $sprint->started_at?->toIso8601String(),
            'completed_at' => $sprint->completed_at?->toIso8601String(),
            'created_at' => $sprint->created_at->toIso8601String(),
            'updated_at' => $sprint->updated_at->toIso8601String(),
        ];
    }
}
