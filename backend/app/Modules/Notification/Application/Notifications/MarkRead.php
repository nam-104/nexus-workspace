<?php

namespace App\Modules\Notification\Application\Notifications;

use App\Modules\Notification\Infrastructure\Persistence\Models\Notification;
use App\Modules\Notification\Infrastructure\Services\NotificationReader;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;

/** Marks notifications of the caller as read: only those they see, as in the list. The first time read is the one kept. */
final class MarkRead
{
    public function __construct(private readonly NotificationReader $reader) {}

    /** @throws ModelNotFoundException<Notification> not in the list of the caller (404), whatever the reason */
    public function one(Request $request, string $id): void
    {
        $this->reader->query($request)->findOrFail($id, ['id']);
        Notification::query()->whereKey($id)->whereNull('read_at')->update(['read_at' => now()]);
    }

    public function all(Request $request): void
    {
        $this->reader->unread($request)->update(['read_at' => now()]);
    }
}
