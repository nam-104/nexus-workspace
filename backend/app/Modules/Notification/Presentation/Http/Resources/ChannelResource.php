<?php

namespace App\Modules\Notification\Presentation\Http\Resources;

use App\Modules\Notification\Application\Channels\OpenedChannel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OpenedChannel
 */
class ChannelResource extends JsonResource
{
    /**
     * @return array<string, string>
     */
    public function toArray(Request $request): array
    {
        return [
            'type' => $this->type,
            'name' => $this->name,
            'auth' => $this->auth,
            'channel_data' => $this->channelData,
        ];
    }
}
