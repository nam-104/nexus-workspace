<?php

use Tests\SchemaTestCase;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

// Tests under tests/Schema run against a freshly migrated database (built by nexus_owner).
pest()->extend(SchemaTestCase::class)->in('Schema');

// Tests under tests/Tenancy send real HTTP requests through the tenant kernel against the migrated schema.
pest()->extend(SchemaTestCase::class)->in('Tenancy');

// Tests under tests/Auth sign in through HTTP (cookie session, CSRF) against the migrated schema.
pest()->extend(SchemaTestCase::class)->in('Auth');

// Groups map to the composer test:* scripts (docs/plan/00-nguyen-tac-va-kiem-thu.md, mục 4).
pest()->group('arch')->in('Architecture');
