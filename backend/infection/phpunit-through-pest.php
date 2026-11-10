<?php

// What Infection starts in place of PHPUnit (infection*.json5, "phpUnit.customPath"): the tests are Pest tests, which
// plain phpunit refuses to run. Infection reads the version of the test framework from "--version" and writes the
// PHPUnit configuration it needs for that version; Pest would answer "5.x" and Infection would then write the
// configuration of a PHPUnit 5, which PHPUnit 13 warns about. So the version question goes to PHPUnit, the rest to Pest.

if (in_array('--version', $_SERVER['argv'], true)) {
    require __DIR__.'/../vendor/phpunit/phpunit/phpunit';

    return;
}

require __DIR__.'/../vendor/pestphp/pest/bin/pest';
