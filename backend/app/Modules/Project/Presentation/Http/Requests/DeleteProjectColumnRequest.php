<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DeleteProjectColumnRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['target_column_id' => ['sometimes', 'required', 'uuid']];
    }

    /**
     * Only the address counts: some proxies drop the body of a DELETE.
     *
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return $this->query();
    }

    public function targetId(): ?string
    {
        $id = $this->validated('target_column_id');

        return is_string($id) ? $id : null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function queryParameters(): array
    {
        return [
            'target_column_id' => ['description' => 'The column of the same status that takes the tasks. Needed when the column has tasks.', 'example' => '0198a1c2-0000-7000-8000-0000000000a1'],
        ];
    }
}
