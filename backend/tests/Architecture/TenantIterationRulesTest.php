<?php

use Tests\Architecture\SourceScanner;

// Work that visits every tenant goes through Shared\MultiTenancy\TenantRunner (one context per tenant, clean-up after
// each, failures collected). Nothing else may walk the list of tenants.

it('lets only the runner and the lister read the list of active tenants', function () {
    $allowed = [
        'app/Shared/MultiTenancy/TenantRunner.php',
        'app/Shared/Contracts/TenantLister.php',
        'app/Modules/Tenant/Infrastructure/Services/EloquentTenantLister.php',
        'app/Modules/Tenant/Infrastructure/Providers/ModuleServiceProvider.php', // binds the contract
    ];
    $violations = [];

    foreach (SourceScanner::files('app') as $path => $source) {
        if (in_array($path, $allowed, true)) {
            continue;
        }

        if (preg_match('/activeTenantIds\s*\(|TenantLister\b/', SourceScanner::code($source)) === 1) {
            $violations[] = "$path walks the tenants itself (use TenantRunner or the RunsForEachTenant command trait)";
        }
    }

    expect($violations)->toBe([]);
});
