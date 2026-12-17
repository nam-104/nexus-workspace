<?php

namespace App\Modules\HRM\Presentation\Http\Resources;

use App\Modules\HRM\Infrastructure\Persistence\Models\ImportJob;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An import of employees and how it went. The report holds the row, the column and what is wrong, never a value of the file,
 * so nothing confidential is in it.
 *
 * @property ImportJob $resource
 */
class ImportJobResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $import = $this->resource;

        return [
            'id' => $import->id,
            'mode' => $import->mode,
            'status' => $import->status,
            'total_rows' => $import->total_rows,
            'created_count' => $import->created_count,
            'error_count' => $import->error_count,
            // jsonb keeps its own order of keys: the entries are put in one order for whoever reads them.
            'errors' => array_map(fn (array $entry): array => ['row' => $entry['row'], 'column' => $entry['column'] ?? null, 'code' => $entry['code']], $import->errors ?? []),
            'created_by_user_id' => $import->created_by_user_id,
            'started_at' => $import->started_at?->toIso8601String(),
            'finished_at' => $import->finished_at?->toIso8601String(),
            'created_at' => $import->created_at->toIso8601String(),
        ];
    }
}
