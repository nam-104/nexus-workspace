<?php

// What Infection starts in place of PHPUnit (infection*.json5, "phpUnit.customPath"): the tests are Pest tests, which
// plain phpunit refuses to run.
//
// 1. Infection reads the version of the test framework from "--version" and writes the PHPUnit configuration it needs
//    for that version; Pest would answer "5.x" and Infection would then write the configuration of a PHPUnit 5, which
//    PHPUnit 13 warns about. So the version question goes to PHPUnit, the rest to Pest.
// 2. Infection finds each test of its coverage report in the JUnit log by class name. The coverage report names a Pest
//    test class "P\Tests\...", the JUnit log writes "Tests\...". Once the run is over, the log gets the same names.
// 3. The JUnit log gives the path of a test file relative to the project; Infection puts its own directory in front of it
//    to tell PHPUnit which files to run for a mutant, so the file is never found and the mutant "dies" without a test
//    having run. The log gets absolute paths.
// 4. Infection counts a mutant as missed only when the output says "OK (" like PHPUnit does; Pest writes "Tests: 58
//    passed" instead, and every mutant whose tests all passed was counted as killed (134 of 604 in one run). A run of
//    a mutant (no "--log-junit") therefore goes to Pest in a child process, and when that exits with 0 the output gets
//    PHPUnit's "OK (" line. A run with "--log-junit" (the first one) stays in this process: it collects the coverage.

if (in_array('--version', $_SERVER['argv'], true)) {
    require __DIR__.'/../vendor/phpunit/phpunit/phpunit';

    return;
}

function absoluteTestPaths(string $xml): string
{
    $root = dirname(__DIR__).DIRECTORY_SEPARATOR;

    return (string) preg_replace_callback('~ file="(tests[\\\\/])~', static fn (array $found): string => ' file="'.$root.$found[1], $xml);
}

foreach ($_SERVER['argv'] as $argument) {
    if (str_starts_with($argument, '--log-junit=')) {
        $junit = substr($argument, strlen('--log-junit='));

        register_shutdown_function(static function () use ($junit): void {
            $xml = is_file($junit) ? file_get_contents($junit) : false;

            if ($xml !== false) {
                file_put_contents($junit, absoluteTestPaths(str_replace(['name="Tests\\', 'class="Tests\\'], ['name="P\\Tests\\', 'class="P\\Tests\\'], $xml)));
            }
        });
    }
}

if (! array_filter($_SERVER['argv'], static fn (string $argument): bool => str_starts_with($argument, '--log-junit='))) {
    $process = proc_open(
        [PHP_BINARY, __DIR__.'/../vendor/pestphp/pest/bin/pest', ...array_slice($_SERVER['argv'], 1)],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
    );
    echo stream_get_contents($pipes[1]);
    $code = proc_close($process);

    if ($code === 0) {
        echo '
OK (all tests of the run passed)
';
    }

    exit($code);
}

require __DIR__.'/../vendor/pestphp/pest/bin/pest';
