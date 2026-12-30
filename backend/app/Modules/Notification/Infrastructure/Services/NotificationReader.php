<?php

namespace App\Modules\Notification\Infrastructure\Services;

use App\Modules\Notification\Infrastructure\Persistence\Models\Notification;
use App\Modules\Notification\Infrastructure\Persistence\Models\NotificationPreference;
use App\Modules\Project\Contracts\WorkPlaces;
use App\Modules\Work\Contracts\LiveComments;
use App\Shared\Contracts\MemberProfiles;
use App\Shared\Contracts\MembershipVerifier;
use App\Shared\Database\Query\CursorPage;
use App\Shared\Database\Query\ListQuery;
use App\Shared\Http\Middleware\RequireHumanUser;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * The notifications a person has in the app: their own, of places they see now and comments that are still there. The query
 * itself leaves the others out, so pages are whole and the number of unread ones is that of the list. They come back when
 * the person sees the place again. Runs inside the tenant context.
 */
final class NotificationReader
{
    public function __construct(
        private readonly WorkPlaces $places,
        private readonly LiveComments $comments,
        private readonly MemberProfiles $profiles,
        private readonly MembershipVerifier $memberships,
        private readonly TenantContext $context,
    ) {}

    /** @return Builder<Notification> */
    public function query(Request $request): Builder
    {
        $self = $this->memberships->activeMembershipId((string) $this->context->current(), (string) RequireHumanUser::personId($request));
        $query = Notification::query()->where('notifications.tenant_user_id', $self)->where('notifications.in_app', true);
        $this->places->narrowToSeenPlaces($request, $query, 'notifications.project_id', 'notifications.task_id');
        $this->comments->narrowToLive($query, 'notifications.comment_id');

        return $query;
    }

    /** @return Builder<Notification> */
    public function unread(Request $request): Builder
    {
        return $this->query($request)->whereNull('notifications.read_at');
    }

    /**
     * Newest first, with the names of the page read in one statement each.
     *
     * @param  array<array-key, mixed>  $input  per_page and cursor
     */
    public function page(Request $request, array $input, bool $unreadOnly): CursorPage
    {
        $page = (new ListQuery(sortable: [], tieBreaker: 'notifications.id'))
            ->paginateByCursor($unreadOnly ? $this->unread($request) : $this->query($request), $input, 'notifications.created_at');
        /** @var list<Notification> $notifications */
        $notifications = $page->items;
        $this->name($notifications);

        return $page;
    }

    /**
     * Those of the notifications named that are still to be told by email to a person who is not the caller: not read in the
     * app, of a type whose email is still on, and under the terms of query().
     *
     * @param  list<string>  $ids
     * @return array{total: int, newest: list<Notification>} with names, at most $most of them
     */
    public function forEmail(string $userId, string $membershipId, array $ids, int $most): array
    {
        $query = Notification::query()->whereKey($ids)->where('notifications.tenant_user_id', $membershipId)
            ->where('notifications.by_email', true)->whereNull('notifications.read_at')
            ->whereNotIn('notifications.type', NotificationPreference::query()->select('type')->where('tenant_user_id', $membershipId)->where('by_email', false));
        $this->places->narrowToPlacesSeenBy($userId, $query, 'notifications.project_id', 'notifications.task_id');
        $this->comments->narrowToLive($query, 'notifications.comment_id');
        $total = $query->count();
        /** @var list<Notification> $newest */
        $newest = $query->orderByDesc('notifications.created_at')->orderByDesc('notifications.id')->limit($most)->get()->all();
        $this->name($newest);

        return ['total' => $total, 'newest' => $newest];
    }

    /** @param  list<Notification>  $notifications */
    private function name(array $notifications): void
    {
        $tasks = $this->places->namesOfTasks(self::ids(array_map(fn (Notification $n): ?string => $n->task_id, $notifications)));
        // The name of the project only where it is what the notification is about: who sees a task may not see its project.
        $projects = $this->places->namesOfProjects(self::ids(array_map(fn (Notification $n): ?string => $n->task_id === null ? $n->project_id : null, $notifications)));
        $actors = self::ids(array_map(fn (Notification $n): ?string => $n->actor_id, $notifications));
        $profiles = $actors === [] ? [] : $this->profiles->profiles($actors);

        foreach ($notifications as $notification) {
            $task = $tasks[$notification->task_id ?? ''] ?? null;
            $project = $notification->task_id === null ? ($projects[$notification->project_id] ?? null) : null;
            $notification->task = $task === null ? null : ['id' => (string) $notification->task_id] + $task;
            $notification->project = $project === null ? null : ['id' => $notification->project_id] + $project;
            $notification->actorName = $profiles[$notification->actor_id ?? '']['full_name'] ?? null;
        }
    }

    /**
     * @param  list<string|null>  $ids
     * @return list<string>
     */
    private static function ids(array $ids): array
    {
        return array_values(array_unique(array_filter($ids, is_string(...))));
    }
}
