<?php

// CI runs the tests with phpunit.coverage.xml (composer coverage). Its test suites must be the ones of phpunit.xml,
// otherwise a folder of tests would run on a developer's machine and silently never run in CI.

it('runs the same test suites in the coverage configuration as in the default one', function () {
    $suites = function (string $file): array {
        $xml = simplexml_load_string((string) file_get_contents(dirname(__DIR__, 2).DIRECTORY_SEPARATOR.$file));
        $found = [];

        foreach ($xml->testsuites->testsuite ?? [] as $suite) {
            $found[(string) $suite['name']] = (string) $suite->directory;
        }

        ksort($found);

        return $found;
    };

    expect($suites('phpunit.xml'))->not->toBeEmpty()
        ->and($suites('phpunit.coverage.xml'))->toBe($suites('phpunit.xml'));
});

it('has a test suite for every folder of tests', function () {
    $root = dirname(__DIR__);
    $xml = simplexml_load_string((string) file_get_contents(dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'phpunit.xml'));
    $declared = [];

    foreach ($xml->testsuites->testsuite ?? [] as $suite) {
        $declared[] = basename((string) $suite->directory);
    }

    $folders = array_map('basename', glob($root.DIRECTORY_SEPARATOR.'*', GLOB_ONLYDIR) ?: []);
    // Support code, not tests (Datasets: shared data sets for tests, loaded by Pest).
    $folders = array_values(array_diff($folders, ['Support', 'Concerns', 'Datasets']));

    expect(array_values(array_diff($folders, $declared)))->toBe([]);
});

// Gate P1-16: every test group of the plan has a composer script, and none of them lets an empty group pass.
it('has a script for every test group that fails when the group is empty', function () {
    $scripts = json_decode((string) file_get_contents(dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'composer.json'), true, 512, JSON_THROW_ON_ERROR)['scripts'];

    foreach (['smoke', 'arch', 'db', 'rls', 'tenant', 'sec', 'auth', 'rbac', 'scope', 'contract'] as $group) {
        expect($scripts)->toHaveKey('test:'.$group);
        expect(json_encode($scripts['test:'.$group]))->not->toContain('do-not-fail-on-empty-test-suite');
    }
});
