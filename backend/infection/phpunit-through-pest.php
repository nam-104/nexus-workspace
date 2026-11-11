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

require __DIR__.'/../vendor/pestphp/pest/bin/pest';
