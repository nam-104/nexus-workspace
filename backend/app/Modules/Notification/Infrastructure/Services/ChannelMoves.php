<?php

namespace App\Modules\Notification\Infrastructure\Services;

use App\Modules\Notification\Domain\ChannelName;
use App\Modules\Notification\Infrastructure\Jobs\AnnounceMovedChannels;
use App\Modules\Notification\Infrastructure\Jobs\EndConnections;
use App\Shared\Contracts\RealtimeAccess;
use App\Shared\MultiTenancy\TenantContext;
use Closure;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Moves the channels of a tenant when somebody in it may see less than before, and tells who is still there.
 *
 * The key changes as the last thing before the transaction commits, once however many rights it took away. In the same
 * transaction, so there is no moment, nor a crash, with the right gone and the channels still there. As the last thing,
 * because the row of the key is locked from then on: held any longer it would have every such change in the tenant wait for
 * the others, and could deadlock with the locks they take next.
 *
 * Once per process (a singleton), as what waits for the commit is kept here.
 */
final class ChannelMoves implements RealtimeAccess
{
    private bool $pending = false;

    private bool $cached = false;

    public function __construct(
        private readonly TenantContext $context,
        private readonly ChannelKeys $keys,
        private readonly Dispatcher $jobs,
    ) {}

    public function narrowed(): void
    {
        if ($this->context->current() === null || DB::transactionLevel() === 0) {
            throw new LogicException('Access is taken away inside a tenant context and its transaction.');
        }
        $this->pending = true;
    }

    public function rolesNarrowed(): void
    {
        $this->narrowed();
        $this->cached = true;
    }

    public function disconnect(string $userId): void
    {
        DB::afterCommit(fn () => $this->attempt(fn () => $this->jobs->dispatch(new EndConnections($userId))));
    }

    /** The outermost transaction is about to commit. What fails here rolls it back. */
    public function committing(): void
    {
        if (! $this->pending) {
            return;
        }
        $cached = $this->cached;
        $this->forget();

        $tenantId = (string) $this->context->current();
        $left = $this->keys->move();

        // Registered now, so it runs after everything the transaction left for after its commit: the permission cache is
        // told by then. Whoever asked in between was judged by the old cache and holds the key made above.
        DB::afterCommit(fn () => $this->attempt(function () use ($tenantId, $left, $cached): void {
            $between = $cached ? $this->context->run($tenantId, fn (): ?string => $this->keys->move()) : null;
            $this->announce($tenantId, array_values(array_filter([$left, $between])));
        }));
    }

    /** The transaction was rolled back, or there is none. */
    public function forget(): void
    {
        $this->pending = $this->cached = false;
    }

    /** @param list<string> $keys */
    private function announce(string $tenantId, array $keys): void
    {
        if ($keys !== []) {
            $this->jobs->dispatch(new AnnounceMovedChannels(array_map(fn (string $key): string => (new ChannelName($tenantId, $key))->tenant(), $keys)));
        }
    }

    /** What was asked for is committed and stays so: a failure here is reported, not shown to who asked. */
    private function attempt(Closure $do): void
    {
        try {
            $do();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
