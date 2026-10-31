<?php

namespace App\Shared\Infrastructure\Queue;

/**
 * Marks a queued job that works on the data of one tenant.
 *
 * Such a job can only be dispatched inside a tenant context. The tenant is stored in the payload at dispatch time by
 * the queue hook (not by the job, so a job cannot name another tenant), and the worker restores it before the job
 * runs and again before its failed() hook. A payload without a tenant makes the job fail at once, without a retry.
 */
interface TenantScopedJob {}
