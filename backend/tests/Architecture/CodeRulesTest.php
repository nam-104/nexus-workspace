<?php

use Tests\Architecture\SourceScanner;

// Rules: docs/architecture/architecture-blueprint.md mục 9 and docs/architecture/shared-foundation.md mục 3, 6.

it('has no catch-all classes such as Helper, CommonService, Utils or Base*', function () {
    $forbidden = '/^(Helpers?|Utils?|CommonService|Common|Base[A-Z]\w*)\.php$/';
    $violations = [];

    foreach (array_keys(SourceScanner::files('app')) as $path) {
        if (preg_match($forbidden, basename($path)) === 1) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});

it('never opens mass assignment with $guarded = []', function () {
    $violations = [];

    foreach (SourceScanner::files('app') as $path => $source) {
        if (preg_match('/\$guarded\s*=\s*\[\s*\]/', $source) === 1) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});

it('never lists tenant_id in $fillable', function () {
    $violations = [];

    foreach (SourceScanner::files('app') as $path => $source) {
        if (preg_match('/\$fillable\s*=\s*\[[^\]]*[\'"]tenant_id[\'"]/s', $source) === 1) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});

it('makes every Eloquent model tenant-bound unless it is a known global model', function () {
    // Models without tenant_id: global tables (docs/architecture/architecture-blueprint.md mục 3).
    $global = ['User', 'Tenant', 'Permission'];
    $violations = [];

    foreach (SourceScanner::files('app') as $path => $source) {
        if (preg_match('/class\s+(\w+)\s+extends\s+(Model|Authenticatable|Pivot)\b/', $source, $m) !== 1) {
            continue;
        }

        $usesTrait = in_array('App\\Shared\\MultiTenancy\\Concerns\\BelongsToTenant', SourceScanner::imports($source), true);

        if (! $usesTrait && ! in_array($m[1], $global, true)) {
            $violations[] = "$path ({$m[1]}) must use BelongsToTenant or be added to the global model list with a reason";
        }
    }

    expect($violations)->toBe([]);
});

it('keeps every Eloquent model in its module under Infrastructure/Persistence/Models', function () {
    $violations = [];

    foreach (SourceScanner::files('app') as $path => $source) {
        if (preg_match('/class\s+\w+\s+extends\s+(Model|Authenticatable|Pivot)\b/', $source) !== 1) {
            continue;
        }

        if (preg_match('#^app/Modules/[^/]+/Infrastructure/Persistence/Models/[^/]+\.php$#', $path) !== 1) {
            $violations[] = "$path is a model outside Modules/<Module>/Infrastructure/Persistence/Models";
        }
    }

    expect($violations)->toBe([]);
});

it('keeps static helpers free of facades and database access', function () {
    $violations = [];

    foreach (SourceScanner::files('app/Shared/Support/Helpers') as $path => $source) {
        foreach (SourceScanner::imports($source) as $import) {
            if (str_starts_with($import, 'Illuminate\\Support\\Facades\\') || str_starts_with($import, 'Illuminate\\Database\\')) {
                $violations[] = "$path imports $import (a helper must be pure; use a Service instead)";
            }
        }
    }

    expect($violations)->toBe([]);
});
