<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use App\Modules\Project\Domain\ProjectStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ChangeProjectStatusRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', 'string', Rule::in(ProjectStatus::MOVABLE_TO)],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'status' => ['description' => 'The status to move to: PLANNED, ACTIVE, ON_HOLD or COMPLETED, as the current one allows (ARCHIVED goes through /archive).', 'example' => 'ACTIVE'],
        ];
    }
}
