<?php

namespace App\Modules\Work\Infrastructure\Services;

use App\Modules\Project\Contracts\WorkPlace;
use App\Modules\Work\Infrastructure\Persistence\Models\Attachment;
use App\Shared\Contracts\MemberProfiles;
use App\Shared\Database\Query\ListQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * How attached files are read for the API: each with the name of who uploaded it, the names of a page in one statement.
 * The files of a deleted comment are not shown. Runs inside the tenant context.
 */
final class AttachmentReader
{
    public function __construct(private readonly MemberProfiles $profiles) {}

    /**
     * One page of the files of a task, or of a project itself, those of its comments among them; with a comment, of that
     * comment only. Whether the caller sees the place has been checked.
     *
     * @param  array<array-key, mixed>  $input
     * @return LengthAwarePaginator<int, mixed>
     */
    public function page(WorkPlace $place, array $input, ?string $commentId = null): LengthAwarePaginator
    {
        $query = $this->query()->where('attachments.project_id', $place->projectId)->where('attachments.task_id', $place->taskId);
        if ($commentId !== null) {
            $query->where('attachments.comment_id', $commentId);
        }

        $page = (new ListQuery(
            sortable: ['created_at' => 'attachments.created_at'],
            defaultSort: 'created_at',
            tieBreaker: 'attachments.id',
        ))->paginate($query, $input);

        /** @var list<Attachment> $attachments */
        $attachments = $page->items();
        $this->name($attachments);

        return $page;
    }

    /** A file that may still be had: not deleted, nor on a deleted comment. Its uploader is not named. */
    public function find(string $id): ?Attachment
    {
        return $this->query()->whereKey($id)->first();
    }

    public function read(string $id): Attachment
    {
        $attachment = $this->query()->whereKey($id)->firstOrFail();
        $this->name([$attachment]);

        return $attachment;
    }

    /**
     * The files of the comments named, the oldest first, in one statement; their uploaders still unnamed.
     *
     * @param  list<string>  $commentIds
     * @return array<string, list<Attachment>> comment id => its files
     */
    public function ofComments(array $commentIds): array
    {
        $found = [];
        foreach ($commentIds === [] ? [] : Attachment::query()->whereIn('comment_id', $commentIds)->orderBy('created_at')->orderBy('id')->get() as $attachment) {
            $found[(string) $attachment->comment_id][] = $attachment;
        }

        return $found;
    }

    /** @return Builder<Attachment> */
    private function query(): Builder
    {
        return Attachment::query()->whereNotExists(fn (QueryBuilder $gone) => $gone->selectRaw('1')->from('comments')
            ->whereColumn('comments.tenant_id', 'attachments.tenant_id')
            ->whereColumn('comments.id', 'attachments.comment_id')
            ->whereNotNull('comments.deleted_at'));
    }

    /** @param  list<Attachment>  $attachments */
    private function name(array $attachments): void
    {
        $uploaders = array_values(array_unique(array_filter(array_map(fn (Attachment $attachment) => $attachment->created_by, $attachments))));
        $profiles = $uploaders === [] ? [] : $this->profiles->profiles($uploaders);

        foreach ($attachments as $attachment) {
            $attachment->uploaderName = $profiles[$attachment->created_by ?? '']['full_name'] ?? null;
        }
    }
}
