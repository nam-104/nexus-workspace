<?php

namespace App\Modules\Project\Presentation\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The burndown of a sprint, as SprintBurndown works it out: numbers only, nothing of any task.
 *
 * @property array{sprint_id: string, timezone: string, total: int|null, remaining: int|null, days: list<array{date: string, total: int|null, remaining: int|null, ideal: float|null}>} $resource
 */
class SprintBurndownResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $burndown = $this->resource;

        return [
            'sprint_id' => $burndown['sprint_id'],
            'timezone' => $burndown['timezone'],
            'total' => $burndown['total'],
            'remaining' => $burndown['remaining'],
            'days' => array_map(fn (array $day): array => [
                'date' => $day['date'], 'total' => $day['total'], 'remaining' => $day['remaining'], 'ideal' => $day['ideal'],
            ], $burndown['days']),
        ];
    }
}
