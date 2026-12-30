<?php

namespace App\Modules\Project\Infrastructure\Services;

use App\Modules\Project\Application\CodeNameSearch;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Shared\Contracts\MemberProfiles;
use App\Shared\Database\Query\ListQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

/**
 * Who can be put in a project workspace or a project, for the person who manages its members and may not hold member.view:
 * the id and the name, nothing else. The search looks at names only, as a match on an e-mail address would give the address away.
 * Whether the caller manages the members has been checked.
 */
final class CandidateReader
{
    public function __construct(
        private readonly WorkspaceRoster $workspaces,
        private readonly ProjectRoster $projects,
        private readonly MemberProfiles $profiles,
        private readonly MemberNames $names,
    ) {}

    /**
     * Who can be put in the workspace: the active people of the tenant who are not in it.
     *
     * @param  array<array-key, mixed>  $input
     * @return LengthAwarePaginator<int, array{id: string, full_name: string}>
     */
    public function forWorkspace(string $workspaceId, array $input): LengthAwarePaginator
    {
        return $this->page($this->workspaces->candidates($workspaceId), $input);
    }

    /**
     * Who can be put in the project: the active people of its workspace who are not in it.
     *
     * @param  array<array-key, mixed>  $input
     * @return LengthAwarePaginator<int, array{id: string, full_name: string}>
     */
    public function forProject(Project $project, array $input): LengthAwarePaginator
    {
        return $this->page($this->projects->candidates($project->id, $this->workspaces->members($project->workspace_id)), $input);
    }

    /**
     * One page, by name.
     *
     * @param  array<array-key, mixed>  $input  the query string: filter[q], page, per_page
     * @return LengthAwarePaginator<int, array{id: string, full_name: string}>
     */
    private function page(Builder $query, array $input): LengthAwarePaginator
    {
        Validator::make($input, ['filter.q' => CodeNameSearch::RULES])->validate();
        $text = trim((string) Arr::get($input, 'filter.q'));
        Arr::forget($input, 'filter.q');

        if ($text !== '') {
            $this->profiles->narrowToNamed($query, 'tenant_users.user_id', $text);
        }
        $this->profiles->orderByName($query, 'tenant_users.user_id');
        $page = (new ListQuery(sortable: [], tieBreaker: 'tenant_users.id'))->paginate($query, $input);

        $ids = array_map('strval', array_column($page->items(), 'user_id'));
        $names = $this->names->of($ids);

        return new Paginator(
            array_map(fn (string $id) => ['id' => $id, 'full_name' => $names[$id] ?? ''], $ids),
            $page->total(), $page->perPage(), $page->currentPage(),
        );
    }
}
