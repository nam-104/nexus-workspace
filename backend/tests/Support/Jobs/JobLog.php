<?php

namespace Tests\Support\Jobs;

use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * What the test jobs saw while they ran: the tenant of the container, the tenant of the database session and the
 * transaction depth, at the moment of each event.
 */
final class JobLog
{
    /** @var list<array{label: string, event: string, tenant: string|null, session: string, level: int}> */
    public static array $entries = [];

    /** How many of the next runs of FailingTenantJob throw. */
    public static int $failTimes = 0;

    public static function reset(): void
    {
        self::$entries = [];
        self::$failTimes = 0;
    }

    public static function record(string $label, string $event): void
    {
        $session = DB::selectOne("select coalesce(current_setting('app.current_tenant_id', true), '') as tenant")?->tenant;

        self::$entries[] = [
            'label' => $label,
            'event' => $event,
            'tenant' => app(TenantContext::class)->current(),
            'session' => is_string($session) ? $session : '',
            'level' => DB::transactionLevel(),
        ];
    }

    /**
     * @return list<array{label: string, event: string, tenant: string|null, session: string, level: int}>
     */
    public static function of(string $label): array
    {
        return array_values(array_filter(self::$entries, fn (array $entry) => $entry['label'] === $label));
    }
}
