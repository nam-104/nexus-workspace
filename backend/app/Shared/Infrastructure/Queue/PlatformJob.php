<?php

namespace App\Shared\Infrastructure\Queue;

/**
 * Marks a queued job that belongs to the platform, not to a tenant (billing runs, cleanups across tenants).
 * It runs without a tenant context. Every queued job must be either a TenantScopedJob or a PlatformJob; an
 * architecture test enforces that, so the choice is always explicit.
 */
interface PlatformJob {}
