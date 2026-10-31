<?php

namespace App\Shared\MultiTenancy\Exceptions;

use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Internal signal of IdentifyTenant: the route pipeline turns a controller exception into a 5xx response
 * instead of rethrowing it, so the middleware throws this to roll back the request transaction.
 */
class RequestRolledBackException extends RuntimeException
{
    public function __construct(public readonly Response $response)
    {
        parent::__construct('The request failed; its transaction was rolled back.');
    }
}
