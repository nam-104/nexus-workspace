<?php

namespace App\Modules\Identity\Application\Auth;

use Illuminate\Support\Carbon;

/**
 * A token that has just been issued. `plainText` exists only here: it is shown to the client once and never stored.
 */
final class IssuedToken
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $plainText,
        public readonly ?Carbon $expiresAt,
    ) {}
}
