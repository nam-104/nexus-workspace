<?php

namespace App\Modules\Work\Presentation\Http\Resources;

use App\Modules\Work\Infrastructure\Persistence\Models\Attachment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A file attached to a task, a project or a comment, as AttachmentReader reads it. Where it is stored is never said.
 *
 * @property Attachment $resource
 */
class AttachmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $file = $this->resource;

        return [
            'id' => $file->id,
            'project_id' => $file->project_id,
            'task_id' => $file->task_id,
            'comment_id' => $file->comment_id,
            'file_name' => $file->original_name,
            'mime_type' => $file->mime_type,
            'size_bytes' => $file->size_bytes,
            'uploaded_by' => $file->created_by === null ? null : ['id' => $file->created_by, 'full_name' => $file->uploaderName],
            'created_at' => $file->created_at->toIso8601String(),
        ];
    }
}
