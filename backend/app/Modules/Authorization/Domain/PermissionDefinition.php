<?php

namespace App\Modules\Authorization\Domain;

use App\Shared\Contracts\DataScope;
use InvalidArgumentException;

/**
 * One permission of the catalog: its code (<object>.<action>), whether it reaches data at a chosen scope, and which
 * built-in roles receive it by default (with the scope they receive).
 */
final readonly class PermissionDefinition
{
    /** Scopes a data permission may be granted at, unless it names its own. */
    public const DATA_SCOPES = [DataScope::Own, DataScope::Department, DataScope::Tenant];

    /** Scopes of a permission over teams that is about who is in them: the teams a person is in count too. */
    public const TEAM_SCOPES = [DataScope::Team, DataScope::Department, DataScope::Tenant];

    /** Scopes of a permission that makes or removes a team: it starts from a department, a team is not there yet. */
    public const DEPARTMENT_SCOPES = [DataScope::Department, DataScope::Tenant];

    /** Scopes of a permission over employees: the rows of the people who share a team count too. */
    public const EMPLOYEE_SCOPES = [DataScope::Own, DataScope::Team, DataScope::Department, DataScope::Tenant];

    /** Scopes of a permission over project workspaces: the ones a person is a member of, or all of them. */
    public const WORKSPACE_SCOPES = [DataScope::Participant, DataScope::Tenant];

    /** Scopes of a permission over projects: the ones a person is in or owns the workspace of, or all of them. */
    public const PROJECT_SCOPES = [DataScope::Participant, DataScope::Tenant];

    /**
     * Scopes of a permission over tasks: the ones I made or am given (within the projects I reach), the ones of the
     * projects I reach, or all of them. No TEAM or DEPARTMENT: a task belongs to a project, not to a department of HRM.
     */
    public const TASK_SCOPES = [DataScope::Own, DataScope::Participant, DataScope::Tenant];

    /** permissions.action and permissions.module column lengths. */
    private const MAX_CODE = 100;

    private const MAX_MODULE = 50;

    /**
     * @param  bool  $scoped  true for business data (department.*, employee.*), false for an on/off permission
     * @param  array<string, DataScope>  $defaults  built-in role code => scope it receives
     * @param  list<DataScope>|null  $scopes  the scopes a data permission offers; null: DATA_SCOPES
     */
    public function __construct(
        public string $code,
        public string $description,
        public bool $scoped = false,
        public array $defaults = [],
        public ?array $scopes = null,
    ) {
        if (preg_match('/^[a-z][a-z_]*(\.[a-z][a-z_]*)+$/', $code) !== 1 || strlen($code) > self::MAX_CODE) {
            throw new InvalidArgumentException("Permission code [{$code}] must look like object.action.");
        }

        if (strlen($this->module()) > self::MAX_MODULE) {
            throw new InvalidArgumentException("Permission code [{$code}] has a module name that is too long.");
        }

        foreach ($defaults as $role => $scope) {
            if ($role === SystemRole::Owner->value) {
                throw new InvalidArgumentException("Permission [{$code}]: the owner holds every permission, do not list it.");
            }

            if (SystemRole::tryFrom($role) === null) {
                throw new InvalidArgumentException("Permission [{$code}]: [{$role}] is not a built-in role.");
            }

            if (! $this->allows($scope)) {
                throw new InvalidArgumentException("Permission [{$code}] cannot be granted at scope [{$scope->value}].");
            }
        }
    }

    /** The first part of the code: employee.salary.view belongs to "employee". */
    public function module(): string
    {
        return explode('.', $this->code, 2)[0];
    }

    /**
     * Scopes this permission can be granted at. An on/off permission is stored with the TENANT scope.
     *
     * @return list<DataScope>
     */
    public function allowedScopes(): array
    {
        return $this->scoped ? ($this->scopes ?? self::DATA_SCOPES) : [DataScope::Tenant];
    }

    public function allows(DataScope $scope): bool
    {
        return in_array($scope, $this->allowedScopes(), true);
    }

    /** The scope a built-in role receives by default, or null when it does not receive this permission. */
    public function defaultFor(SystemRole $role): ?DataScope
    {
        return $this->defaults[$role->value] ?? null;
    }
}
