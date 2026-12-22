<?php

namespace App\Modules\Authorization\Infrastructure\Services;

use App\Shared\Contracts\DataScope;

/**
 * What one person reaches with one permission, worked out once per request by DataScopeEvaluator: the scope they hold
 * (null: not at all), the employee and department it starts from, and, once something asks, the departments below theirs, the teams they are
 * in and everybody in those teams; for PARTICIPANT, the workspaces they are a member of.
 */
final class ScopeReach
{
    /** @var list<string>|null */
    public ?array $subtree = null;

    /** @var list<string>|null */
    public ?array $teamIds = null;

    /** @var list<string>|null */
    public ?array $teamMembers = null;

    /** @var list<string>|null */
    public ?array $workspaceIds = null;

    public function __construct(
        public readonly ?DataScope $scope,
        public readonly ?string $employeeId = null,
        public readonly ?string $departmentId = null,
    ) {}
}
