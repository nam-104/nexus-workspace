<?php

namespace App\Modules\Authorization\Presentation\Console;

use App\Modules\Authorization\Application\Catalog\SyncPermissions;
use App\Modules\Authorization\Domain\PermissionCatalog;
use Illuminate\Console\Command;

/**
 * Copies the permission catalog into the database. Migrations run it on their own; run it after a deployment that
 * changed the catalog without a migration.
 */
final class SyncPermissionsCommand extends Command
{
    protected $signature = 'authorization:sync-permissions {--database='.SyncPermissions::CONNECTION.' : Connection allowed to write the permissions table}';

    protected $description = 'Copy the permission catalog into the permissions table';

    public function handle(SyncPermissions $sync): int
    {
        $database = $this->option('database');
        $result = $sync(PermissionCatalog::all(), is_string($database) ? $database : SyncPermissions::CONNECTION);

        if ($result->changedNothing()) {
            $this->components->info('Permissions are up to date ('.count(PermissionCatalog::all()).').');

            return self::SUCCESS;
        }

        foreach (['created' => $result->created, 'updated' => $result->updated, 'deprecated' => $result->deprecated, 'restored' => $result->restored] as $label => $codes) {
            foreach ($codes as $code) {
                $this->components->twoColumnDetail($code, $label);
            }
        }

        if ($result->defaultGrants > 0) {
            $this->components->info("Granted the new permissions to existing built-in roles ({$result->defaultGrants}).");
        }

        return self::SUCCESS;
    }
}
