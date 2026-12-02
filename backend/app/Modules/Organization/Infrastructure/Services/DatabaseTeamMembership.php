<?php

namespace App\Modules\Organization\Infrastructure\Services;

use App\Shared\Contracts\TeamMembership;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * team_members joined to teams, so a soft-deleted team counts for nobody. The tenant is in every statement besides RLS.
 */
class DatabaseTeamMembership implements TeamMembership
{
    public function __construct(private readonly TenantContext $context) {}

    public function teamIdsOf(string $employeeId): array
    {
        $tenantId = $this->context->current();
        if ($tenantId === null) {
            return [];
        }

        return $this->strings(
            $this->liveMembers($tenantId)->where('team_members.employee_id', $employeeId)->pluck('team_members.team_id')->all(),
        );
    }

    public function memberIdsOf(array $teamIds): array
    {
        $tenantId = $this->context->current();
        if ($tenantId === null || $teamIds === []) {
            return [];
        }

        return $this->strings(
            $this->liveMembers($tenantId)->whereIn('team_members.team_id', $teamIds)->distinct()->pluck('team_members.employee_id')->all(),
        );
    }

    public function whereEmployeeInTeams(EloquentBuilder|QueryBuilder $query, string $column, array $teamIds): void
    {
        $tenantId = $this->context->current();
        if ($tenantId === null || $teamIds === []) {
            $query->whereRaw('false');

            return;
        }

        $query->whereIn($column, $this->liveMembers($tenantId)->select('team_members.employee_id')->whereIn('team_members.team_id', $teamIds));
    }

    private function liveMembers(string $tenantId): QueryBuilder
    {
        return DB::query()
            ->from('team_members')
            ->join('teams', fn ($join) => $join->on('teams.id', '=', 'team_members.team_id')->on('teams.tenant_id', '=', 'team_members.tenant_id'))
            ->where('team_members.tenant_id', $tenantId)
            ->whereNull('teams.deleted_at');
    }

    /**
     * @param  array<int, mixed>  $values
     * @return list<string>
     */
    private function strings(array $values): array
    {
        return array_values(array_map('strval', $values));
    }
}
