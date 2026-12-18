<?php

namespace App\Modules\Tenant\Infrastructure\Services;

use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\Contracts\MemberProfiles;
use App\Shared\Contracts\MemberRoles;
use App\Shared\Database\Query\ListQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The members of the current workspace, one page at a time. The membership rows are this module's own (tenant scope and
 * row-level security limit them to the workspace); the name, the e-mail and the roles come from the Identity and
 * Authorization modules through their contracts: a text search and the role filter are conditions those modules add to
 * this query (an EXISTS over their own tables), so the database narrows, counts and pages the members in one statement
 * and no list of ids travels between the modules.
 */
class MemberQuery
{
    public const MAX_SEARCH_LENGTH = 100;

    public function __construct(
        private readonly MemberProfiles $profiles,
        private readonly MemberRoles $roles,
    ) {}

    /**
     * @param  array<array-key, mixed>  $input  the query string: filter[membership_status], filter[role_id], search, sort, page, per_page
     * @return LengthAwarePaginator<int, MemberRow>
     */
    public function page(array $input): LengthAwarePaginator
    {
        $filter = is_array($input['filter'] ?? null) ? $input['filter'] : [];
        $roleId = $filter['role_id'] ?? null;
        unset($filter['role_id']);
        $input['filter'] = $filter;

        $list = new ListQuery(
            sortable: ['created_at' => 'created_at'],
            filterable: ['membership_status' => 'status'],
            defaultSort: '-created_at',
        );

        $query = TenantUser::query();

        if ($roleId !== null) {
            if (! is_string($roleId) || ! Str::isUuid($roleId)) {
                throw ValidationException::withMessages(['filter.role_id' => 'The role must be a role id.']);
            }
            $this->roles->narrowToHolders($query->getQuery(), 'tenant_users.tenant_id', 'tenant_users.user_id', $roleId);
        }

        $search = $this->search($input['search'] ?? null);
        if ($search !== null) {
            $this->profiles->narrowToMatching($query->getQuery(), 'tenant_users.user_id', $search);
        }

        $page = $list->paginate($query, $input);

        /** @var list<TenantUser> $members */
        $members = array_values($page->items());
        $userIds = array_map(fn (TenantUser $member) => (string) $member->user_id, $members);
        $profiles = $this->profiles->profiles($userIds);
        $roles = $this->roles->rolesOf($userIds);

        $rows = array_map(function (TenantUser $member) use ($profiles, $roles): MemberRow {
            $id = (string) $member->user_id;

            return new MemberRow(
                userId: $id,
                fullName: $profiles[$id]['full_name'] ?? '',
                email: $profiles[$id]['email'] ?? '',
                membershipStatus: $member->status,
                suspensionReason: $member->suspension_reason,
                isOwner: (bool) $member->is_owner,
                employeeId: $member->employee_id,
                joinedAt: $member->created_at,
                roles: $roles[$id] ?? [],
            );
        }, $members);

        return new Paginator($rows, $page->total(), $page->perPage(), $page->currentPage());
    }

    private function search(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) || mb_strlen(trim($value)) > self::MAX_SEARCH_LENGTH) {
            throw ValidationException::withMessages(['search' => 'The search must be a text of at most '.self::MAX_SEARCH_LENGTH.' characters.']);
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
