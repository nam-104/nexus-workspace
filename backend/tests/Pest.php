<?php

use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

// Groups map to the composer test:* scripts (docs/plan/00-nguyen-tac-va-kiem-thu.md, mục 4).
pest()->group('arch')->in('Architecture');
