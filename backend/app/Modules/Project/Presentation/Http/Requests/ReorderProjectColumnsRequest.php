<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use App\Modules\Project\Infrastructure\Persistence\Models\ProjectColumn;
use Illuminate\Foundation\Http\FormRequest;

class ReorderProjectColumnsRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'column_ids' => ['required', 'array', 'list', 'max:'.ProjectColumn::MAX_PER_PROJECT],
            'column_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
        ];
    }

    /** @return list<string> */
    public function columnIds(): array
    {
        /** @var list<string> */
        return $this->validated('column_ids');
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'column_ids' => ['description' => 'The ids of all the columns of the project, in their new order.', 'example' => ['0198a1c2-0000-7000-8000-0000000000a0', '0198a1c2-0000-7000-8000-0000000000a1']],
        ];
    }
}
