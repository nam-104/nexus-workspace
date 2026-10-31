<?php

namespace App\Shared\Infrastructure\Console;

/**
 * The signature fragment of a command that works once per tenant (see RunsForEachTenant).
 */
final class ForEachTenantOptions
{
    public const SIGNATURE = '{--tenant=* : Run only for this tenant id (repeatable); default is every active tenant} {--fail-fast : Stop at the first tenant that fails}';
}
