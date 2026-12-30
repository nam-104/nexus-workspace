<?php

namespace App\Modules\Notification\Infrastructure\Services;

use App\Modules\Notification\Domain\NotificationType;
use App\Modules\Notification\Infrastructure\Persistence\Models\Notification;
use App\Shared\Contracts\MembershipVerifier;
use App\Shared\Contracts\TenantNames;
use App\Shared\Contracts\UserDirectory;
use App\Shared\MultiTenancy\TenantContext;

/**
 * The text of the email that tells a person of their notifications, as things are at this moment: what they no longer see,
 * have read or turned the email off for is not in it. It never quotes a comment. Runs inside the tenant context.
 */
final class NotificationEmail
{
    /** The most notifications an email lists; of more it says how many. */
    public const int MOST = 20;

    public function __construct(
        private readonly NotificationReader $reader,
        private readonly MembershipVerifier $memberships,
        private readonly UserDirectory $users,
        private readonly TenantNames $tenants,
        private readonly TenantContext $context,
    ) {}

    /**
     * @param  list<string>  $ids
     * @return array{to: string, subject: string, body: string}|null null when there is nobody or nothing to tell
     */
    public function compose(string $userId, string $membershipId, array $ids): ?array
    {
        $tenantId = (string) $this->context->current();
        $workspace = $this->tenants->nameOfActive($tenantId);
        $person = $this->users->findById($userId);
        if ($workspace === null || $person === null || $person['status'] !== 'ACTIVE' || $this->memberships->activeMembershipId($tenantId, $userId) !== $membershipId) {
            return null;
        }
        ['total' => $total, 'newest' => $newest] = $this->reader->forEmail($userId, $membershipId, $ids, self::MOST);
        if ($total === 0) {
            return null;
        }
        $workspace = self::line($workspace);
        $items = array_map(fn (Notification $n): string => '- '.self::line(self::sentence($n))."\n  ".self::link($n, $tenantId), $newest);
        if ($total > count($newest)) {
            $items[] = '- and '.($total - count($newest)).' more';
        }

        return [
            'to' => $person['email'],
            'subject' => ($total === 1 ? 'A new notification' : "{$total} new notifications")." in {$workspace}",
            'body' => "New for you in the workspace {$workspace}:\n\n".implode("\n\n", $items)."\n\nYou choose in the app, for each workspace, what you get by email.\n",
        ];
    }

    private static function sentence(Notification $notification): string
    {
        $about = $notification->task ?? $notification->project ?? ['code' => ''];
        $place = $about['code'].' '.($about['title'] ?? $about['name'] ?? '');
        $actor = $notification->actorName;

        return match ($notification->type) {
            NotificationType::TaskAssigned => ($actor === null ? 'You were given the task ' : "{$actor} gave you the task ").$place,
            NotificationType::CommentMentioned => ($actor === null ? 'You were mentioned' : "{$actor} mentioned you").' in a comment on '.$place,
            NotificationType::TaskDue => "The task {$place} is due on {$notification->due_date?->toDateString()}",
        };
    }

    /** The tenant is in it because the app may be open in another one. */
    private static function link(Notification $notification, string $tenantId): string
    {
        return rtrim((string) config('app.frontend_url'), '/')."/projects/{$notification->project_id}".($notification->task_id === null ? '' : "/tasks/{$notification->task_id}")."?tenant={$tenantId}";
    }

    /** Names and titles are what people typed: they stay on the line they are put in. */
    private static function line(string $text): string
    {
        return trim((string) preg_replace('/[\s\p{C}]+/u', ' ', $text));
    }
}
