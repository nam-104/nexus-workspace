<?php

namespace App\Modules\Authorization\Infrastructure\Services;

use App\Shared\Contracts\DataScope;

/**
 * What one person reaches with one permission, worked out once per request by DataScopeEvaluator: the scope they hold
 * (null: not at all), the employee and department it starts from, and, once something asks, the departments below theirs.
 */
final class ScopeReach
{
    /** @var list<string>|null */
    public ?array $subtree = null;

    public function __construct(
        public readonly ?DataScope $scope,
        public readonly ?string $employeeId = null,
        public readonly ?string $departmentId = null,
    ) {}
}
