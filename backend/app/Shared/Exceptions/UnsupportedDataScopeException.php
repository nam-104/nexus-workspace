<?php

namespace App\Shared\Exceptions;

use App\Shared\Contracts\DataScope;
use RuntimeException;

/**
 * A permission was given with a scope nothing implements yet (TEAM, PARTICIPANT: Phase 2 and 3 plug them in). The API
 * does not let anyone give such a scope, so this means the data was changed by hand. It is a server error on purpose:
 * answering "nothing" would hide it, and answering "everything" would leak data. The response stays a plain
 * "server_error"; the code below is in the message and the log.
 */
class UnsupportedDataScopeException extends RuntimeException
{
    public const string CODE = 'data_scope_unsupported';

    public function __construct(public readonly string $permission, public readonly DataScope $scope)
    {
        parent::__construct(self::CODE.": [{$permission}] is given with the scope {$scope->value}, which has no implementation yet.");
    }
}
