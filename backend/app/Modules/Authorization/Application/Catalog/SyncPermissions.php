<?php

namespace App\Modules\Authorization\Application\Catalog;

use App\Modules\Authorization\Domain\PermissionDefinition;
use App\Modules\Authorization\Domain\SystemRole;
use App\Modules\Authorization\Infrastructure\Services\PermissionCacheVersion;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Copies the permission catalog into the permissions table. Running it again changes nothing. A code that left the
 * catalog is marked deprecated (rows that refer to it stay), and comes back to life if the code returns.
 *
 * A permission that is new to the catalog is also granted, with its default scope, to the existing Admin and Member
 * roles of every tenant, in the same transaction. Nothing else is granted again: a permission a workspace removed from
 * one of these roles stays removed (a restored permission is not new).
 *
 * The application role may only read the table, so this runs on the migration connection.
 */
final class SyncPermissions
{
    public const CONNECTION = 'pgsql_migrate';

    public function __construct(private readonly PermissionCacheVersion $version) {}

    /** Sees the roles of every tenant; the migration role may switch to it (docs/database/provisioning.md). */
    private const BYPASS_ROLE = 'nexus_rls_bypass';

    /**
     * @param  list<PermissionDefinition>  $definitions
     */
    public function __invoke(array $definitions, ?string $connection = self::CONNECTION): PermissionSyncResult
    {
        if ($definitions === []) {
            throw new LogicException('Refusing to sync an empty permission catalog: it would deprecate every permission.');
        }

        $db = DB::connection($connection);

        $result = $db->transaction(function () use ($db, $definitions): PermissionSyncResult {
            // One sync at a time: two deployments starting together must not both insert the same new code.
            $db->statement('LOCK TABLE permissions IN SHARE ROW EXCLUSIVE MODE');

            $existing = [];
            foreach ($db->table('permissions')->get(['action', 'module', 'description', 'deprecated_at']) as $row) {
                $existing[(string) $row->action] = $row;
            }

            $created = $updated = $restored = [];

            foreach ($definitions as $definition) {
                $row = $existing[$definition->code] ?? null;
                $values = ['module' => $definition->module(), 'description' => $definition->description];

                if ($row === null) {
                    $db->table('permissions')->insert(['action' => $definition->code, ...$values]);
                    $created[] = $definition->code;

                    continue;
                }

                $changed = $row->module !== $values['module'] || $row->description !== $values['description'];
                $revived = $row->deprecated_at !== null;

                if ($changed || $revived) {
                    $db->table('permissions')->where('action', $definition->code)->update([...$values, 'deprecated_at' => null]);
                }
                if ($revived) {
                    $restored[] = $definition->code;
                } elseif ($changed) {
                    $updated[] = $definition->code;
                }
            }

            $codes = array_map(fn (PermissionDefinition $d) => $d->code, $definitions);
            $deprecated = array_values(array_map('strval', $db->table('permissions')
                ->whereNotIn('action', $codes)
                ->whereNull('deprecated_at')
                ->orderBy('action')
                ->pluck('action')
                ->all()));

            if ($deprecated !== []) {
                $db->table('permissions')->whereIn('action', $deprecated)->update(['deprecated_at' => $db->raw('CURRENT_TIMESTAMP')]);
            }

            $byCode = [];
            foreach ($definitions as $definition) {
                $byCode[$definition->code] = $definition;
            }
            $granted = $this->grantDefaults($db, array_map(fn (string $code) => $byCode[$code], $created));

            return new PermissionSyncResult($created, $updated, $deprecated, $restored, $granted);
        });

        // Cached permission sets may hold a code that is now deprecated, or miss a newly granted one.
        if (! $result->changedNothing()) {
            $this->version->bumpGlobal();
        }

        return $result;
    }

    /**
     * @param  list<PermissionDefinition>  $new
     * @return int number of role grants added
     */
    private function grantDefaults(ConnectionInterface $db, array $new): int
    {
        $granted = 0;
        if ($new === []) {
            return $granted;
        }

        // Row-level security hides every tenant's roles from a session without a tenant, so the grants run as the
        // BYPASSRLS role; SET LOCAL never outlives the transaction.
        $db->statement('SET LOCAL ROLE '.self::BYPASS_ROLE);

        foreach ($new as $definition) {
            foreach ([SystemRole::Admin, SystemRole::Member] as $system) {
                if (($scope = $definition->defaultFor($system)) === null) {
                    continue;
                }

                $granted += $db->affectingStatement(<<<'SQL'
                    INSERT INTO role_permissions (tenant_id, role_id, permission_id, data_scope)
                    SELECT r.tenant_id, r.id, p.id, ?
                    FROM roles r
                    JOIN permissions p ON p.action = ?
                    WHERE r.is_system AND r.code = ?
                    ON CONFLICT DO NOTHING
                    SQL, [$scope->value, $definition->code, $system->value]);
            }
        }

        $db->statement('RESET ROLE');

        return $granted;
    }
}
