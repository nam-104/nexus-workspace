<?php

namespace Tests\Architecture;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Reads the application source so architecture tests can check boundaries without booting Laravel.
 */
final class SourceScanner
{
    /**
     * @return array<string, string> relative path (from backend/) => file contents
     */
    public static function files(string $relativeDirectory): array
    {
        // No dependency on the framework: these tests must also pass when run on their own.
        $root = dirname(__DIR__, 2);
        $directory = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relativeDirectory);

        if (! is_dir($directory)) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
                $files[$relative] = (string) file_get_contents($file->getPathname());
            }
        }

        ksort($files);

        return $files;
    }

    /**
     * The source without comments, so a comment that names a forbidden call is not mistaken for the call.
     */
    public static function code(string $source): string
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

    /**
     * Fully qualified names imported by `use` statements (functions and constants are ignored).
     *
     * @return list<string>
     */
    public static function imports(string $source): array
    {
        preg_match_all('/^use\s+([A-Za-z0-9_\\\\]+)(?:\s+as\s+\w+)?;/m', $source, $matches);

        return $matches[1];
    }

    /**
     * Module name of a path such as app/Modules/Identity/..., or null outside app/Modules.
     */
    public static function moduleOf(string $relativePath): ?string
    {
        return preg_match('#^app/Modules/([^/]+)/#', $relativePath, $matches) === 1 ? $matches[1] : null;
    }
}
