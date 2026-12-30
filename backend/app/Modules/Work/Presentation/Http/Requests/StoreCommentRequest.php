<?php

namespace App\Modules\Work\Presentation\Http\Requests;

use App\Modules\Work\Infrastructure\Persistence\Models\Comment;
use Illuminate\Foundation\Http\FormRequest;

class StoreCommentRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'body' => self::body(),
            'parent_id' => ['nullable', 'uuid'],
        ];
    }

    /**
     * Text the database takes: no NUL, and (the "u") nothing but UTF-8.
     *
     * @return list<string>
     */
    public static function body(): array
    {
        return ['bail', 'required', 'string', 'regex:/^[^\x00]+$/Du', 'max:'.Comment::MAX_BODY];
    }

    public function parentId(): ?string
    {
        $parent = $this->validated('parent_id');

        return is_string($parent) ? $parent : null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'body' => ['description' => 'The text, in Markdown, at most 10000 characters. HTML typed in it is shown as typed. Mention a person with their user id, at most 20 people: @{0198a1c2-0000-7000-8000-000000000011}.', 'example' => 'Works on **iOS** now.'],
            'parent_id' => ['description' => 'The comment this one replies to, for good: of the same task or project and no reply itself. Null or left out: none.', 'example' => null],
        ];
    }
}
