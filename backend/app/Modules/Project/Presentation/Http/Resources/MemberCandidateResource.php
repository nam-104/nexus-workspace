<?php

namespace App\Modules\Project\Presentation\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A person who can be put in a project workspace or a project: the account id and the name, on purpose nothing else.
 *
 * @property array{id: string, full_name: string} $resource
 */
class MemberCandidateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return ['id' => $this->resource['id'], 'full_name' => $this->resource['full_name']];
    }
}
