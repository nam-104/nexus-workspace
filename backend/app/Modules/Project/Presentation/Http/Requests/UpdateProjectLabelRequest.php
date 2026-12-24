<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateProjectLabelRequest extends FormRequest
{
    private const FIELDS = ['name', 'color'];

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:50', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'color' => ['sometimes', 'required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/D'],
        ];
    }

    /**
     * At least one of the fields.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isEmpty() && $this->changes() === []) {
                $validator->errors()->add('name', 'Send at least one of name and color.');
            }
        }];
    }

    /**
     * The fields sent, as they are to be written.
     *
     * @return array{name?: string, color?: string}
     */
    public function changes(): array
    {
        /** @var array{name?: string, color?: string} */
        return array_intersect_key($this->all(), array_flip(self::FIELDS));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'New name, unique in the project (letter case ignored).', 'example' => 'defect'],
            'color' => ['description' => 'New color as #RRGGBB.', 'example' => '#0E8A16'],
        ];
    }
}
