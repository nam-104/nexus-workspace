<?php

namespace App\Modules\Organization\Application\Teams;

use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Modules\Organization\Infrastructure\Persistence\Models\Team;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * What the team.* scope of the caller allows on the teams a request names. The route has already checked that the caller
 * holds the permission; here it is only a question of which teams. Refusals are the same 403 the permission middleware
 * gives.
 */
final class TeamAccess
{
    public function __construct(private readonly DataScopeFilter $scope) {}

    /**
     * May the caller make a team in this department? The department must exist (422 otherwise) and lie in the scope of
     * team.create (403): someone with DEPARTMENT scope can only make teams in their own department and below.
     */
    public function forCreate(Request $request, string $departmentId): void
    {
        $department = Department::query()->find($departmentId)
            ?? throw new BusinessException('team_department_not_found', 'The department does not exist.', 422);

        $this->require($this->scope->covers($request, 'team.create', $department));
    }

    /**
     * May the caller use the permission on this team? (404 for a team that is not there is the route's business, so this
     * runs on a team already loaded.)
     */
    public function forTeam(Request $request, string $permission, Team $team): void
    {
        $this->require($this->scope->covers($request, $permission, $team));
    }

    private function require(bool $allowed): void
    {
        if (! $allowed) {
            throw new AuthorizationException;
        }
    }
}
