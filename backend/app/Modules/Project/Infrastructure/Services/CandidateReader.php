<?php

namespace App\Modules\Project\Infrastructure\Services;

use App\Modules\Project\Application\CodeNameSearch;
use App\Shared\Contracts\MemberProfiles;
use App\Shared\Database\Query\ListQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

/**
 * Who can be put in a project workspace, for the person who manages its members and may not hold member.view: the id and
 * the name, nothing else. The search looks at names only, as a match on an e-mail address would give the address away.
 * Whether the caller manages the workspace has been checked.
 */
final class CandidateReader
{
    public function __construct(
        private readonly WorkspaceRoster $roster,
        private readonly MemberProfiles $profiles,
        private readonly MemberNames $names,
    ) {}

    /**
     * One page, by name.
     *
     * @param  array<array-key, mixed>  $input  the query string: filter[q], page, per_page
     * @return LengthAwarePaginator<int, array{id: string, full_name: string}>
     */
    public function page(string $workspaceId, array $input): LengthAwarePaginator
    {
        Validator::make($input, ['filter.q' => CodeNameSearch::RULES])->validate();
        $text = trim((string) Arr::get($input, 'filter.q'));
        Arr::forget($input, 'filter.q');

        $query = $this->roster->candidates($workspaceId);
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
