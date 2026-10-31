<?php

use Tests\Architecture\SourceScanner;

// Rules: docs/architecture/architecture-blueprint.md mục 5 (and mirrored in deptrac.yaml).

it('lets a module use another module only through its Contracts or Events', function () {
    $violations = [];

    foreach (SourceScanner::files('app/Modules') as $path => $source) {
        $own = SourceScanner::moduleOf($path);

        foreach (SourceScanner::imports($source) as $import) {
            if (preg_match('/^App\\\\Modules\\\\([^\\\\]+)\\\\(.*)$/', $import, $m) !== 1 || $m[1] === $own) {
                continue;
            }

            if (! preg_match('/^(Contracts|Events)\\\\/', $m[2])) {
                $violations[] = "$path imports $import (only {$m[1]}\\Contracts and {$m[1]}\\Events are public)";
            }
        }
    }

    expect($violations)->toBe([]);
});

it('keeps Shared independent of business modules', function () {
    $violations = [];

    foreach (SourceScanner::files('app/Shared') as $path => $source) {
        if (str_contains($source, 'App\\Modules\\')) {
            $violations[] = "$path references App\\Modules";
        }
    }

    expect($violations)->toBe([]);
});

it('has no circular dependency between modules', function () {
    $graph = [];

    foreach (SourceScanner::files('app/Modules') as $path => $source) {
        $own = SourceScanner::moduleOf($path);

        if ($own === null) {
            continue;
        }

        foreach (SourceScanner::imports($source) as $import) {
            if (preg_match('/^App\\\\Modules\\\\([^\\\\]+)\\\\/', $import, $m) === 1 && $m[1] !== $own) {
                $graph[$own][$m[1]] = true;
            }
        }
    }

    $visit = function (string $module, array $trail) use (&$visit, $graph): ?array {
        if (in_array($module, $trail, true)) {
            return [...$trail, $module];
        }

        foreach (array_keys($graph[$module] ?? []) as $next) {
            if ($cycle = $visit($next, [...$trail, $module])) {
                return $cycle;
            }
        }

        return null;
    };

    $cycles = [];

    foreach (array_keys($graph) as $module) {
        if ($cycle = $visit($module, [])) {
            $cycles[] = implode(' -> ', $cycle);
        }
    }

    expect($cycles)->toBe([]);
});

it('keeps controllers thin: no direct database access', function () {
    $violations = [];

    foreach (SourceScanner::files('app/Modules') as $path => $source) {
        if (! str_contains($path, '/Presentation/Http/Controllers/')) {
            continue;
        }

        if (preg_match('/Facades\\\\DB\b|\bDB::/', $source) === 1) {
            $violations[] = "$path uses the DB facade (call a UseCase instead)";
        }
    }

    expect($violations)->toBe([]);
});

it('does not let Shared read tables owned by a module, except known cases', function () {
    // Known violation, removed in task P1-05 (TenantResolver / MembershipVerifier contracts).
    $known = ['app/Shared/MultiTenancy/Middleware/IdentifyTenant.php'];

    $violations = [];

    foreach (SourceScanner::files('app/Shared') as $path => $source) {
        if (in_array($path, $known, true)) {
            continue;
        }

        if (preg_match('/table\(\s*[\'"](tenants|tenant_users|users|employees|departments|roles|permissions)[\'"]/', $source) === 1) {
            $violations[] = "$path reads a module-owned table directly";
        }
    }

    expect($violations)->toBe([]);
});
