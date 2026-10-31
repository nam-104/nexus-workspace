<?php

use Tests\SchemaTestCase;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

// Tests under tests/Schema run against a freshly migrated database (built by nexus_owner).
pest()->extend(SchemaTestCase::class)->in('Schema');

// Groups map to the composer test:* scripts (docs/plan/00-nguyen-tac-va-kiem-thu.md, mục 4).
pest()->group('arch')->in('Architecture');
