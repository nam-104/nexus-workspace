<?php

namespace App\Modules\Identity\Presentation\Http\Resources;

use App\Modules\Identity\Infrastructure\Persistence\Models\PersonalAccessToken;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A token as listed: never the secret, only what lets a person recognise a device.
 *
 * @mixin PersonalAccessToken
 */
class TokenResource extends JsonResource
{
    public function __construct($resource, private readonly ?string $currentTokenId = null)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            // True for the token that made this request.
            'current' => $this->currentTokenId !== null && $this->id === $this->currentTokenId,
        ];
    }
}
