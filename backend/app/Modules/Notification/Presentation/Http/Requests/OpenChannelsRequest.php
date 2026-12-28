<?php

namespace App\Modules\Notification\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OpenChannelsRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            // Signed as "socket:channel:data", so nothing but the two numbers of a socket id may be in it: with a colon one
            // could move the borders and have another channel signed.
            'socket_id' => ['bail', 'required', 'string', 'max:50', 'regex:/^[0-9]+\.[0-9]+$/D'],
            'project_id' => ['nullable', 'uuid'],
        ];
    }

    public function socketId(): string
    {
        return (string) $this->validated('socket_id');
    }

    public function projectId(): ?string
    {
        $project = $this->validated('project_id');

        return is_string($project) ? $project : null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'socket_id' => ['description' => 'The id the realtime server gave the connection when it was made.', 'example' => '123456789.987654321'],
            'project_id' => ['description' => 'The project on the screen. Null or left out: only the channel of the caller.', 'example' => '0198a1c2-0000-7000-8000-000000000070'],
        ];
    }
}
