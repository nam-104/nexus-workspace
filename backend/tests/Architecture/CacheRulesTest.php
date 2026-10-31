<?php

use Tests\Architecture\SourceScanner;

// Rules of docs/architecture/shared-foundation.md (cache): module code reaches the cache only through
// Shared\Infrastructure\Cache\TenantCache (tenant data) or GlobalCache (data of no tenant).

const CACHE_HOME = 'app/Shared/Infrastructure/Cache/';

/** The source without comments, so a comment that names a forbidden call is not mistaken for the call. */
function codeOnly(string $source): string
{
    $code = '';

    foreach (token_get_all($source) as $token) {
        if (is_array($token)) {
            if ($token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT) {
                $code .= $token[1];
            }
        } else {
            $code .= $token;
        }
    }

    return $code;
}

it('keeps the cache and Redis behind TenantCache and GlobalCache', function () {
    $violations = [];

    foreach (SourceScanner::files('app') as $path => $source) {
        if (str_starts_with($path, CACHE_HOME)) {
            continue;
        }

        $imports = SourceScanner::imports($source);
        $direct = array_filter($imports, fn (string $import) => in_array($import, [
            'Illuminate\\Support\\Facades\\Cache',
            'Illuminate\\Support\\Facades\\Redis',
            'Illuminate\\Contracts\\Cache\\Factory',
            'Illuminate\\Contracts\\Cache\\Repository',
            'Illuminate\\Cache\\Repository',
            'Illuminate\\Contracts\\Redis\\Factory',
        ], true));

        if ($direct !== [] || preg_match('/(?<![\w>:$])cache\s*\(/', $source) === 1 || preg_match('/\bCache::|\bRedis::/', $source) === 1) {
            $violations[] = "$path reaches the cache or Redis directly (use TenantCache or GlobalCache)";
        }
    }

    expect($violations)->toBe([]);
});

it('never wipes or scans a shared Redis from application code', function () {
    $violations = [];

    foreach (SourceScanner::files('app') as $path => $source) {
        if (preg_match('/flushdb|flushall|->keys\s*\(|[\'"]keys[\'"]|Cache::(?:store\([^)]*\)->)?flush\s*\(/i', codeOnly($source)) === 1) {
            $violations[] = "$path can wipe or scan Redis (FLUSHDB, FLUSHALL, KEYS or Cache::flush)";
        }
    }

    expect($violations)->toBe([]);
});

it('does not give cache classes a way to write an entry without a time to live', function () {
    $violations = [];

    foreach (SourceScanner::files('app/Shared/Infrastructure/Cache') as $path => $source) {
        if (preg_match('/->forever\s*\(|function\s+forever\b|->rememberForever\s*\(/', codeOnly($source)) === 1) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});
