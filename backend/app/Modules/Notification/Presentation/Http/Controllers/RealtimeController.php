<?php

namespace App\Modules\Notification\Presentation\Http\Controllers;

use App\Modules\Notification\Application\Channels\OpenChannels;
use App\Modules\Notification\Presentation\Http\Requests\OpenChannelsRequest;
use App\Modules\Notification\Presentation\Http\Resources\ChannelResource;
use Illuminate\Http\JsonResponse;

/**
 * @group Realtime
 *
 * The realtime server speaks the Pusher protocol. Its events only say that something changed: read it again from the API.
 */
class RealtimeController
{
    /**
     * Open channels
     *
     * What a connection to the realtime server needs to listen. Subscribe to each channel with its `name`, `auth` and
     * `channel_data` exactly as they are here; they work for this `socket_id` only.
     *
     * - `tenant`: says `channel.rotated`, without data, when the names below have changed. Always there.
     * - `user`: what concerns the caller. Always there.
     * - `project`: with a `project_id` the caller sees (`project.view`). Says nothing about tasks.
     * - `project.tasks`: when the caller sees every task of that project (`task.view`). Who sees only their own tasks does not
     *   get it, and hears of those on `user`.
     *
     * The names change when somebody in the workspace loses access to something: ask again on `channel.rotated`
     * (after a random wait of some seconds, as everybody in the workspace is told at once), after every reconnect, and now and
     * then, as the event can be missed.
     *
     * @response 200 {"data": [{"type": "tenant", "name": "private-tenant.0198a1c2-0000-7000-8000-000000000001.5f0c7c1e-6f0e-4b0e-9d3b-0d3f0b9a1c11.tenant", "auth": "key:signature", "channel_data": "{\"user_id\":\"0198a1c2-0000-7000-8000-000000000010\"}"}, {"type": "user", "name": "private-tenant.0198a1c2-0000-7000-8000-000000000001.5f0c7c1e-6f0e-4b0e-9d3b-0d3f0b9a1c11.user.0198a1c2-0000-7000-8000-000000000010", "auth": "key:signature", "channel_data": "{\"user_id\":\"0198a1c2-0000-7000-8000-000000000010\"}"}]}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"socket_id": ["The socket id field format is invalid."]}}}}
     * @response 429 {"error": {"code": "too_many_requests", "message": "Too many requests."}}
     */
    public function open(OpenChannelsRequest $request, OpenChannels $open): JsonResponse
    {
        return ChannelResource::collection($open($request, $request->socketId(), $request->projectId()))
            ->response()->header('Cache-Control', 'no-store');
    }
}
