<?php

namespace Tests;

use Tests\Concerns\MigratesSchema;

/**
 * Base class of the tests that need the real schema: each test starts from a freshly migrated database.
 */
abstract class SchemaTestCase extends TestCase
{
    use MigratesSchema;
}
