<?php

namespace App\Modules\Notification\Infrastructure\Services;

use App\Modules\Notification\Infrastructure\Persistence\Models\ChannelKey;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Support\Str;

/** The key in the names of the realtime channels of the current tenant. Runs inside a tenant context. */
final class ChannelKeys
{
    public function __construct(private readonly TenantContext $context) {}

    /** The key as it is now, made when the tenant has none yet. */
    public function current(): string
    {
        return $this->existing() ?? $this->make();
    }

    /**
     * Gives the tenant a new key and returns the one it had, or null when it had none.
     *
     * A tenant without a key gets one all the same: a request may be making the first one right now, for somebody it judged
     * before the change. The insert waits for that request, and the key it made is then replaced.
     */
    public function move(): ?string
    {
        if (ChannelKey::query()->insertOrIgnore(['tenant_id' => $this->context->current()]) > 0) {
            return null;
        }
        $row = ChannelKey::query()->lockForUpdate()->sole();
        $left = $row->channel_key;
        $row->forceFill(['channel_key' => (string) Str::uuid()])->save();

        return $left;
    }

    /** The key as it is now, or null when nobody in the tenant has asked for a channel yet. */
    public function existing(): ?string
    {
        $key = ChannelKey::query()->value('channel_key');

        return is_string($key) ? $key : null;
    }

    /** Of two requests that make the first key, one waits for the other here and then reads the key that one made. */
    private function make(): string
    {
        ChannelKey::query()->insertOrIgnore(['tenant_id' => $this->context->current()]);

        return (string) ChannelKey::query()->sole()->channel_key;
    }
}
