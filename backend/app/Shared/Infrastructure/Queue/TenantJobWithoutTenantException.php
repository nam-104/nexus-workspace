<?php

namespace App\Shared\Infrastructure\Queue;

use RuntimeException;

/**
 * A tenant-scoped job reached a worker without a tenant in its payload (pushed by hand, or by code that bypassed
 * the queue hook). It is failed without running and without retries.
 */
class TenantJobWithoutTenantException extends RuntimeException {}
