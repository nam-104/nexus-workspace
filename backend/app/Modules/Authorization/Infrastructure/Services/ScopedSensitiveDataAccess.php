<?php

namespace App\Modules\Authorization\Infrastructure\Services;

use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Shared\Contracts\DataScope;
use App\Shared\Contracts\PermissionChecker;
use App\Shared\Contracts\SensitiveDataAccess;
use App\Shared\Http\Middleware\RequireHumanUser;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Sensitive data is shown only to a person who holds its permission for the whole workspace (TENANT scope).
 *
 * A narrower scope (OWN, DEPARTMENT) needs to know whether this record is the person's own or in their department,
 * which is the DataScopeEvaluator of P1-11; until then such a grant hides the field (better hidden by mistake than
 * shown by mistake). The person's permissions are read once per request, so a list costs no query per row.
 */
final class ScopedSensitiveDataAccess implements SensitiveDataAccess
{
    private const REQUEST_KEY = 'authz.sensitive_data_access';

    public function __construct(
        private readonly PermissionChecker $permissions,
        private readonly TenantContext $context,
    ) {}

    public function allows(Request $request, string $permission, mixed $record): bool
    {
        if (PermissionCatalog::find($permission) === null) {
            throw new InvalidArgumentException("Unknown permission [{$permission}]: add it to PermissionCatalog.");
        }

        return ($this->effective($request)[$permission] ?? null) === DataScope::Tenant;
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
