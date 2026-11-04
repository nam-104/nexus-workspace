<?php

namespace App\Modules\Authorization\Application\Catalog;

use App\Modules\Authorization\Domain\PermissionDefinition;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Copies the permission catalog into the permissions table. Running it again changes nothing. A code that left the
 * catalog is marked deprecated (rows that refer to it stay), and comes back to life if the code returns.
 *
 * The application role may only read the table, so this runs on the migration connection.
 */
final class SyncPermissions
{
    public const CONNECTION = 'pgsql_migrate';

    /**
     * @param  list<PermissionDefinition>  $definitions
     */
    public function __invoke(array $definitions, ?string $connection = self::CONNECTION): PermissionSyncResult
    {
        if ($definitions === []) {
            throw new LogicException('Refusing to sync an empty permission catalog: it would deprecate every permission.');
        }

        $db = DB::connection($connection);

        return $db->transaction(function () use ($db, $definitions): PermissionSyncResult {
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

            return new PermissionSyncResult($created, $updated, $deprecated, $restored);
        });
    }
}
