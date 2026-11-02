<?php

namespace App\Modules\Tenant\Application\Integration;

use Illuminate\Support\Carbon;

/**
 * An integration token that has just been issued. `plainText` exists only here: it is shown once and never stored.
 */
final class IssuedIntegrationToken
{
    /**
     * @param  list<string>  $abilities
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $plainText,
        public readonly array $abilities,
        public readonly Carbon $expiresAt,
    ) {}
}
