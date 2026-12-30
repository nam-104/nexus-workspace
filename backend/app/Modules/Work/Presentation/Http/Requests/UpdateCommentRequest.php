<?php

namespace App\Modules\Work\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCommentRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'body' => StoreCommentRequest::body(),
            'parent_id' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'body' => ['description' => 'The new text, in Markdown, at most 10000 characters. Somebody new can be mentioned while that makes at most 20 people.', 'example' => 'Works on **iOS** and Android now.'],
            'parent_id' => ['description' => 'Not accepted: a reply stays under its comment.', 'example' => null],
        ];
    }
}
