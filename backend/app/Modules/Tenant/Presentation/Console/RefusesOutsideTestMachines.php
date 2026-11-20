<?php

namespace App\Modules\Tenant\Presentation\Console;

/**
 * For the commands that exist only to prepare end-to-end browser tests: anything but a local or test environment is
 * refused before the command does anything.
 */
trait RefusesOutsideTestMachines
{
    private function refusesHere(): bool
    {
        if (app()->environment(['local', 'testing'])) {
            return false;
        }

        $this->components->error('This command only runs where APP_ENV is local or testing.');

        return true;
    }
}
