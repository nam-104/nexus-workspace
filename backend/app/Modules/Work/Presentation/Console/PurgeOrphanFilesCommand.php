<?php

namespace App\Modules\Work\Presentation\Console;

use App\Modules\Work\Application\Attachments\PurgeOrphanFiles;
use App\Shared\Infrastructure\Console\ForEachTenantOptions;
use App\Shared\Infrastructure\Console\RunsForEachTenant;
use Illuminate\Console\Command;

/**
 * Removes attached files that nothing points at any more. Safe to run again. Nothing schedules it yet.
 */
final class PurgeOrphanFilesCommand extends Command
{
    use RunsForEachTenant;

    protected $signature = 'work:purge-orphan-files {--min-age=3600 : Leave files younger than this many seconds} '.ForEachTenantOptions::SIGNATURE;

    protected $description = 'Delete attached files that no attachment points at';

    public function handle(PurgeOrphanFiles $purge): int
    {
        $age = $this->option('min-age');

        if (! is_string($age) || ! ctype_digit($age)) {
            $this->components->error('--min-age is a number of seconds.');

            return self::FAILURE;
        }

        return $this->runForEachTenant(function (string $tenantId) use ($purge, $age): void {
            $this->components->twoColumnDetail($tenantId, $purge((int) $age).' removed');
        });
    }
}
