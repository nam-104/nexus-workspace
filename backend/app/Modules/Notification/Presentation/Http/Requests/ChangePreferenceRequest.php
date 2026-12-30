<?php

namespace App\Modules\Notification\Presentation\Http\Requests;

use App\Modules\Notification\Domain\NotificationType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ChangePreferenceRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'type' => ['bail', 'required', 'string', Rule::enum(NotificationType::class)],
            'in_app' => ['required_without:by_email', 'boolean'],
            'by_email' => ['required_without:in_app', 'boolean'],
        ];
    }

    public function type(): NotificationType
    {
        return NotificationType::from((string) $this->validated('type'));
    }

    /** @return array{in_app?: bool, by_email?: bool} */
    public function changes(): array
    {
        $changes = [];
        foreach (['in_app', 'by_email'] as $channel) {
            if ($this->has($channel)) {
                $changes[$channel] = $this->boolean($channel);
            }
        }

        return $changes;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'type' => ['description' => 'What it is about: task_assigned, comment_mentioned or task_due.', 'example' => 'comment_mentioned'],
            'in_app' => ['description' => 'Whether to be told in the app. Left out: stays as it is; one of the two is needed.', 'example' => true],
            'by_email' => ['description' => 'Whether to be told by email. Left out: stays as it is.', 'example' => false],
        ];
    }
}
