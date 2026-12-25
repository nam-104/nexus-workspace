<?php

namespace App\Modules\Work\Infrastructure\Services;

use App\Modules\Project\Contracts\WorkPlace;
use App\Modules\Work\Infrastructure\Persistence\Models\Comment;
use App\Shared\Contracts\MemberProfiles;
use App\Shared\Database\Query\ListQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * How comments are read for the API: each with the number of its live replies (reply_count), its writer and its text as
 * HTML; the writers of a page in one statement, the HTML from the cache (CommentHtml). A deleted comment is only read while
 * it still has live replies, to keep their place, and its text is not made into HTML. Runs inside the tenant context.
 */
final class CommentReader
{
    public function __construct(
        private readonly MemberProfiles $profiles,
        private readonly CommentHtml $html,
    ) {}

    /**
     * One page of the comments of a task, or of a project itself: those that are no reply, or with filter[parent_id] the
     * replies to one. Whether the caller sees the place has been checked.
     *
     * @param  array<array-key, mixed>  $input
     * @return LengthAwarePaginator<int, mixed>
     */
    public function page(WorkPlace $place, array $input): LengthAwarePaginator
    {
        $query = $this->query()->where('comments.project_id', $place->projectId)->where('comments.task_id', $place->taskId);
        if (! isset($input['filter']['parent_id'])) {
            $query->whereNull('comments.parent_comment_id');
        }
        $query->where(fn (Builder $shown) => $shown->whereNull('comments.deleted_at')->orWhereExists(fn (QueryBuilder $replies) => self::liveReplies($replies->selectRaw('1'))));

        $page = (new ListQuery(
            sortable: ['created_at' => 'comments.created_at'],
            filterable: ['parent_id' => 'comments.parent_comment_id'],
            defaultSort: 'created_at',
            tieBreaker: 'comments.id',
        ))->paginate($query, $input);

        /** @var list<Comment> $comments */
        $comments = $page->items();
        $this->complete($comments);

        return $page;
    }

    /** The live comment as the API shows it, read back after a write. */
    public function read(string $id): Comment
    {
        $comment = $this->query()->whereNull('comments.deleted_at')->whereKey($id)->firstOrFail();
        $this->complete([$comment]);

        return $comment;
    }

    /** @return Builder<Comment> */
    private function query(): Builder
    {
        return Comment::query()->withTrashed()
            ->select('comments.*')
            ->selectSub(fn (QueryBuilder $count) => self::liveReplies($count->selectRaw('count(*)')), 'reply_count');
    }

    private static function liveReplies(QueryBuilder $query): QueryBuilder
    {
        return $query->from('comments as replies')
            ->whereColumn('replies.tenant_id', 'comments.tenant_id')
            ->whereColumn('replies.project_id', 'comments.project_id')
            ->whereColumn('replies.parent_comment_id', 'comments.id')
            ->whereNull('replies.deleted_at');
    }

    /** @param  list<Comment>  $comments */
    private function complete(array $comments): void
    {
        $bodies = [];
        $writers = [];
        foreach ($comments as $comment) {
            if ($comment->deleted_at === null) {
                $bodies[$comment->id] = $comment->body;
            }
            if ($comment->created_by !== null) {
                $writers[$comment->created_by] = $comment->created_by;
            }
        }

        $html = $this->html->of($bodies);
        $profiles = $writers === [] ? [] : $this->profiles->profiles(array_values($writers));
        foreach ($comments as $comment) {
            $comment->bodyHtml = $html[$comment->id] ?? null;
            $comment->authorName = $profiles[$comment->created_by ?? '']['full_name'] ?? null;
        }
    }
}
