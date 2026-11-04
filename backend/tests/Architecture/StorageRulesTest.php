<?php

use Tests\Architecture\SourceScanner;

// Rules of docs/architecture/shared-foundation.md (storage): module code stores files only through
// Shared\Infrastructure\Storage\TenantStorage (tenant files) or GlobalStorage (files of no tenant).

const STORAGE_HOME = 'app/Shared/Infrastructure/Storage/';

it('keeps files behind TenantStorage and GlobalStorage', function () {
    $violations = [];

    foreach (SourceScanner::files('app') as $path => $source) {
        if (str_starts_with($path, STORAGE_HOME)) {
            continue;
        }

        $code = SourceScanner::code($source);
        $imports = SourceScanner::imports($source);
        $direct = array_filter($imports, fn (string $import) => in_array($import, [
            'Illuminate\Support\Facades\Storage',
            'Illuminate\Support\Facades\File',
            'Illuminate\Filesystem\Filesystem',
            'Illuminate\Contracts\Filesystem\Factory',
            'Illuminate\Contracts\Filesystem\Filesystem',
        ], true));

        // A call of the PHP function, not a method call ($x->rename()) nor a method declaration (function rename()).
        $nativeCall = '/(?<![\w>:$])(?<!function )(?:file_put_contents|file_get_contents|fopen|unlink|mkdir|rmdir|rename|copy|touch|symlink|storage_path|public_path)\s*\(/';

        if ($direct !== [] || preg_match($nativeCall, $code) === 1 || preg_match('/\bStorage::|\bFile::/', $code) === 1) {
            $violations[] = "$path touches files directly (use TenantStorage or GlobalStorage)";
        }
    }

    expect($violations)->toBe([]);
});
