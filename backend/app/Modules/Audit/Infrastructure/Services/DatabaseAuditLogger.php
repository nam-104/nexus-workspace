<?php

namespace App\Modules\Audit\Infrastructure\Services;

use App\Shared\Contracts\AuditLogger;
use App\Shared\Http\Middleware\RequireHumanUser;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Writes to audit_logs on the given connection (the default one otherwise), so the entry joins the open transaction of
 * the action. The insert returns nothing: an entry without a tenant could not be read back under row-level security.
 */
class DatabaseAuditLogger implements AuditLogger
{
    /** A key holding one of these words is stored as hidden, whatever its value. */
    private const array SECRET_WORDS = ['password', 'token', 'secret'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly Request $request,
    ) {}

    public function record(
        string $action,
        ?string $resourceType = null,
        ?string $resourceId = null,
        array $oldValues = [],
        array $newValues = [],
        ?string $connection = null,
        ?string $actorId = null,
    ): void {
        $caller = $this->request->user();

        DB::connection($connection)->table('audit_logs')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $this->context->current(),
            // An integration token acts for the workspace, not for a person: no actor.
            'actor_id' => $actorId ?? ($caller !== null && RequireHumanUser::isPerson($caller) ? (string) $caller->getAuthIdentifier() : null),
            'action' => $action,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'old_values' => $oldValues === [] ? null : json_encode($this->hideSecrets($oldValues), JSON_THROW_ON_ERROR),
            'new_values' => $newValues === [] ? null : json_encode($this->hideSecrets($newValues), JSON_THROW_ON_ERROR),
            'ip_address' => $this->request->ip(),
            'user_agent' => Str::limit((string) $this->request->userAgent(), 1000, '') ?: null,
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function hideSecrets(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && Str::contains(Str::lower($key), self::SECRET_WORDS)) {
                $values[$key] = '[hidden]';
            } elseif (is_array($value)) {
                $values[$key] = $this->hideSecrets($value);
            }
        }

        return $values;
    }
}
