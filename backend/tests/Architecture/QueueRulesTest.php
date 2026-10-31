<?php

use Tests\Architecture\SourceScanner;

// Rules of docs/architecture/shared-foundation.md (queue): every queued job states whether it works for one tenant or
// for the platform, and application code does not push to the queue behind the tenant hook.

const QUEUE_HOME = 'app/Shared/Infrastructure/Queue/';

it('makes every queued class a TenantScopedJob or a PlatformJob', function () {
    $violations = [];

    foreach (SourceScanner::files('app') as $path => $source) {
        if (str_starts_with($path, QUEUE_HOME)) {
            continue;
        }

        $code = SourceScanner::code($source);

        if (preg_match('/\bclass\s+(\w+)[^{]*\bimplements\b([^{]*)\{/s', $code, $m) !== 1) {
            continue;
        }

        $implements = $m[2];

        if (preg_match('/\bShouldQueue\w*\b/', $implements) !== 1) {
            continue;
        }

        if (preg_match('/\b(TenantScopedJob|PlatformJob)\b/', $implements) !== 1) {
            $violations[] = "$path ({$m[1]}) is queued but is neither a TenantScopedJob nor a PlatformJob";
        }
    }

    expect($violations)->toBe([]);
});

it('does not let a class be both a tenant job and a platform job', function () {
    $violations = [];

    foreach (SourceScanner::files('app') as $path => $source) {
        $code = SourceScanner::code($source);

        if (preg_match('/\bimplements\b[^{]*\bTenantScopedJob\b/s', $code) === 1 && preg_match('/\bimplements\b[^{]*\bPlatformJob\b/s', $code) === 1) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});

it('keeps pushing to the queue behind the tenant hook out of application code', function () {
    $violations = [];

    foreach (SourceScanner::files('app') as $path => $source) {
        if (str_starts_with($path, QUEUE_HOME)) {
            continue;
        }

        $code = SourceScanner::code($source);
        $imports = SourceScanner::imports($source);

        if (in_array('Illuminate\\Support\\Facades\\Queue', $imports, true) || preg_match('/\bQueue::|->pushRaw\s*\(|createPayloadUsing/', $code) === 1) {
            $violations[] = "$path pushes to the queue directly (dispatch a job class instead)";
        }
    }

    expect($violations)->toBe([]);
});
