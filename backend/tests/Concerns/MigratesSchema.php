<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Artisan;

/**
 * Gives every test a freshly migrated schema, built by the migration role (nexus_owner) exactly as in production.
 * Running migrate:fresh each time also proves the migrations can be repeated. Tests seed data through the
 * BYPASSRLS connection and read it back through the application connection.
 */
trait MigratesSchema
{
    protected function setUpMigratesSchema(): void
    {
        $exitCode = Artisan::call('migrate:fresh', ['--database' => 'pgsql_migrate', '--force' => true]);

        if ($exitCode !== 0) {
            throw new \RuntimeException('migrate:fresh failed: '.Artisan::output());
        }
    }
}
