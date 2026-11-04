<?php

namespace App\Modules\Authorization\Infrastructure\Listeners;

use App\Modules\Authorization\Application\Catalog\SyncPermissions;
use App\Modules\Authorization\Domain\PermissionCatalog;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Schema;

/**
 * After migrations ran forwards, the permissions table matches the catalog: a fresh database (and every schema test)
 * starts with every permission. Rollbacks and dry runs (--pretend) are left alone.
 */
final class SyncPermissionsAfterMigrations
{
    public function __construct(private readonly Migrator $migrator, private readonly SyncPermissions $sync) {}

    public function handle(MigrationsEnded $event): void
    {
        if ($event->method !== 'up' || ($event->options['pretend'] ?? false)) {
            return;
        }

        // The connection the migrations just ran on (migrate --database=...), which may write the table.
        $connection = $this->migrator->getConnection();

        if (! Schema::connection($connection)->hasColumn('permissions', 'deprecated_at')) {
            return;
        }

        ($this->sync)(PermissionCatalog::all(), $connection);
    }
}
