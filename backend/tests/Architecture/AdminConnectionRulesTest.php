<?php

use Tests\Architecture\SourceScanner;

// Rule of docs/plan/p1-12-tenant-admin-audit-ke-hoach.md (mục 1.3): the super-admin connection (pgsql_admin, BYPASSRLS)
// is named only in the admin layer of the Tenant module, so no request of a tenant can end up on it by accident.

const ADMIN_CONNECTION_HOME = 'app/Modules/Tenant/Infrastructure/Admin/';

it('names the super-admin connection only in the admin layer of the Tenant module', function () {
    $violations = [];

    foreach (SourceScanner::files('app') as $path => $source) {
        if (str_starts_with($path, ADMIN_CONNECTION_HOME)) {
            continue;
        }

        if (preg_match('/pgsql_admin|DB_ADMIN_/', $source) === 1) {
            $violations[] = "$path uses the super-admin connection (only ".ADMIN_CONNECTION_HOME.' may)';
        }
    }

    expect($violations)->toBe([]);
});

it('keeps the super-admin connection out of the routes', function () {
    $violations = [];

    foreach (SourceScanner::files('routes') as $path => $source) {
        if (preg_match('/pgsql_admin|DB_ADMIN_/', $source) === 1) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});
