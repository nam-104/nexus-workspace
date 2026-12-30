<?php

namespace App\Modules\Work\Application\Comments;

use App\Modules\Project\Contracts\WorkPlace;
use App\Modules\Project\Contracts\WorkPlaces;
use App\Modules\Work\Events\CommentActivityRecorded;
use App\Modules\Work\Infrastructure\Persistence\Models\Comment;
use App\Modules\Work\Infrastructure\Persistence\Models\CommentMention;
use App\Modules\Work\Infrastructure\Services\CommentReader;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Exceptions\BusinessException;
use App\Shared\Http\Middleware\RequireHumanUser;
use App\Shared\Security\Sanitization\Mentions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Comments on the tasks and projects of the current tenant. Runs inside the tenant context; CommentAccess has checked who.
 *
 * - The place is held first (WorkPlaces::hold: 404 when it is gone, 409 when the project is archived), then the comment.
 * - A reply goes under a live comment of the same task or project that is no reply itself (422 comment_parent_invalid
 *   otherwise), locked for share, which deleting it waits for.
 * - The people mentioned in the text (@{user id}) must be ones who can be addressed there (WorkPlaces::peopleAt; 422
 *   comment_mention_invalid otherwise, the same answer whether they exist or not). A change is only asked about the people
 *   it adds: somebody mentioned before may have left. At most Comment::MAX_MENTIONS of them (422 comment_mentions_too_many),
 *   which a change that adds nobody is not held to: the text may be older than the limit. comment_mentions follows the text,
 *   for the names and the notifications.
 * - The same text again changes nothing. Deleting is soft and takes the mentions away; the replies stay.
 *
 * Every change writes one audit entry and dispatches CommentActivityRecorded, which say who did what to which comment and
 * never what the comment says.
 */
final class ManageComments
{
    public function __construct(
        private readonly WorkPlaces $places,
        private readonly CommentReader $reader,
        private readonly AuditLogger $audit,
        private readonly Request $request,
    ) {}

    public function create(WorkPlace $place, string $body, ?string $parentId, string $writerId): Comment
    {
        $id = DB::transaction(function () use ($place, $body, $parentId, $writerId): string {
            $this->places->hold($place);
            $parent = $parentId === null ? null : $this->parent($place, $parentId);

            $comment = new Comment(['project_id' => $place->projectId, 'task_id' => $place->taskId, 'parent_comment_id' => $parent?->id, 'body' => $body]);
            $comment->forceFill(['created_by' => $writerId])->save();
            $people = Mentions::in($body);
            $this->mention($place, $comment, $people, count($people));
            $this->record('comment.created', $comment, mentioned: $people);

            return $comment->id;
        });

        return $this->reader->read($id);
    }

    public function update(WorkPlace $place, Comment $comment, string $body): Comment
    {
        DB::transaction(function () use ($place, $comment, $body): void {
            $comment = $this->lock($place, $comment);
            if ($comment->body === $body) {
                return;
            }
            $before = Mentions::in($comment->body);
            $after = Mentions::in($body);
            $comment->forceFill(['body' => $body, 'edited_at' => now()])->save();
            $this->forget($comment, array_values(array_diff($before, $after)));
            $added = array_values(array_diff($after, $before));
            $this->mention($place, $comment, $added, count($after));
            $this->record('comment.updated', $comment, mentioned: $added);
        });

        return $this->reader->read($comment->id);
    }

    public function delete(WorkPlace $place, Comment $comment): void
    {
        DB::transaction(function () use ($place, $comment): void {
            $comment = $this->lock($place, $comment);
            $comment->delete();
            CommentMention::query()->where('comment_id', $comment->id)->delete();
            // Whose it was: it may be another person's.
            $this->record('comment.deleted', $comment, ['created_by' => $comment->created_by]);
        });
    }

    /**
     * @param  list<string>  $userIds  people the comment does not mention yet
     * @param  int  $total  the people it mentions with them
     */
    private function mention(WorkPlace $place, Comment $comment, array $userIds, int $total): void
    {
        if ($userIds !== [] && $total > Comment::MAX_MENTIONS) {
            throw new BusinessException('comment_mentions_too_many', 'A comment can mention at most '.Comment::MAX_MENTIONS.' people.', 422, ['max' => Comment::MAX_MENTIONS]);
        }
        $people = $this->places->peopleAt($place, $userIds);
        $unknown = array_values(array_diff($userIds, array_keys($people)));
        if ($unknown !== []) {
            throw new BusinessException('comment_mention_invalid', 'Only active members of the project and owners of its workspace can be mentioned.', 422, ['user_ids' => $unknown]);
        }
        // In one statement, which the model does not fill the tenant in for: it is that of the comment.
        CommentMention::query()->insert(array_map(fn (string $membership): array => [
            'tenant_id' => $comment->tenant_id, 'comment_id' => $comment->id, 'tenant_user_id' => $membership,
        ], array_values($people)));
    }

    /** @param  list<string>  $userIds  people the comment mentions no more */
    private function forget(Comment $comment, array $userIds): void
    {
        $gone = $userIds === [] ? [] : CommentMention::withPeople()->where('comment_mentions.comment_id', $comment->id)
            ->whereIn('tenant_users.user_id', $userIds)->pluck('comment_mentions.tenant_user_id')->all();
        if ($gone !== []) {
            CommentMention::query()->where('comment_id', $comment->id)->whereIn('tenant_user_id', $gone)->delete();
        }
    }

    /** The comment read again under its lock; deleted meanwhile is a 404 like any other. */
    private function lock(WorkPlace $place, Comment $comment): Comment
    {
        $this->places->hold($place);

        return Comment::query()->whereKey($comment->id)->lockForUpdate()->firstOrFail();
    }

    private function parent(WorkPlace $place, string $id): Comment
    {
        return Comment::query()
            ->where('project_id', $place->projectId)->where('task_id', $place->taskId)->whereNull('parent_comment_id')
            ->whereKey($id)->sharedLock()->first()
            ?? throw new BusinessException('comment_parent_invalid', 'A reply needs a comment of the same task or project that is not a reply itself.', 422);
    }

    /**
     * @param  array<string, mixed>  $gone  what to keep of a comment that is deleted, besides where it was
     * @param  list<string>  $mentioned  the users it mentions now and did not before
     */
    private function record(string $action, Comment $comment, array $gone = [], array $mentioned = []): void
    {
        $place = ['project_id' => $comment->project_id, 'task_id' => $comment->task_id];
        $values = ['parent_id' => $comment->parent_comment_id, ...$gone];
        [$old, $new] = $gone === [] ? [[], $values] : [$values, []];

        $this->audit->record($action, 'comment', $comment->id, $old === [] ? [] : $place + $old, $new === [] ? [] : $place + $new);
        event(new CommentActivityRecorded($action, $comment->project_id, $comment->task_id, $comment->id, RequireHumanUser::personId($this->request), $old, $new, $mentioned));
    }
}
