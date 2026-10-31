<?php

namespace App\Shared\Exceptions;

use InvalidArgumentException;
use RuntimeException;

/**
 * A business rule was violated. Rendered as { "error": { "code", "message", "details" } }.
 *
 * Allowed statuses: 422 (rule not satisfied), 409 (conflicts with current state), 403 (not permitted).
 */
class BusinessException extends RuntimeException
{
    private const ALLOWED_STATUSES = [403, 409, 422];

    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
        public readonly array $details = [],
    ) {
        if (! in_array($status, self::ALLOWED_STATUSES, true)) {
            throw new InvalidArgumentException('BusinessException status must be one of 403, 409, 422.');
        }

        parent::__construct($message);
    }
}
