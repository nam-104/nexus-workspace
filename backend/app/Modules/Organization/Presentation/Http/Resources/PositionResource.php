<?php

namespace App\Modules\Organization\Presentation\Http\Resources;

use App\Modules\Organization\Infrastructure\Persistence\Models\Position;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A position of the workspace.
 *
 * @property Position $resource
 */
class PositionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $position = $this->resource;

        return [
            'id' => $position->id,
            'name' => $position->name,
            'code' => $position->code,
            'level' => $position->level,
            'created_at' => $position->created_at->toIso8601String(),
        ];
    }
}
