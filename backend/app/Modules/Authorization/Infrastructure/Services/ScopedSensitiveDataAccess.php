<?php

namespace App\Modules\Authorization\Infrastructure\Services;

use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Shared\Contracts\DataScope;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\PermissionChecker;
use App\Shared\Contracts\ScopedRecord;
use App\Shared\Contracts\SensitiveDataAccess;
use App\Shared\Http\Middleware\RequireHumanUser;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Sensitive data is shown to a person who holds its permission at a scope that reaches the record: TENANT reaches every
 * record; OWN and DEPARTMENT ask DataScopeFilter whether this record is the person's own or in their department.
 *
 * A record that cannot say whose it is (it is not a ScopedRecord) is reached by TENANT only: better hidden by mistake
 * than shown by mistake. The person's permissions, and what their scope reaches, are worked out once per request, so a
 * list costs no query per row.
 */
final class ScopedSensitiveDataAccess implements SensitiveDataAccess
{
    private const REQUEST_KEY = 'authz.sensitive_data_access';

    public function __construct(
        private readonly PermissionChecker $permissions,
        private readonly TenantContext $context,
        private readonly DataScopeFilter $scopes,
    ) {}

    public function allows(Request $request, string $permission, mixed $record): bool
    {
        if (PermissionCatalog::find($permission) === null) {
            throw new InvalidArgumentException("Unknown permission [{$permission}]: add it to PermissionCatalog.");
        }

        $scope = $this->effective($request)[$permission] ?? null;
        if ($scope === null) {
            return false;
        }
        if ($scope === DataScope::Tenant) {
            return true;
        }

        return $record instanceof ScopedRecord && $this->scopes->covers($request, $permission, $record);
    }

    /**
     * @return array<string, DataScope>
     */
    private function effective(Request $request): array
    {
        $caller = $request->user();
        $tenantId = $this->context->current();
        if ($caller === null || ! RequireHumanUser::isPerson($caller) || $tenantId === null) {
            return [];
        }

        $userId = (string) $caller->getAuthIdentifier();
        $key = $tenantId.':'.$userId;
        $known = $request->attributes->get(self::REQUEST_KEY);
        if (is_array($known) && ($known['key'] ?? null) === $key) {
            return $known['effective'];
        }

        $effective = $this->permissions->effective($userId);
        $request->attributes->set(self::REQUEST_KEY, ['key' => $key, 'effective' => $effective]);

        return $effective;
    }
}
