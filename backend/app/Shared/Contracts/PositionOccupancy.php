<?php

namespace App\Shared\Contracts;

/**
 * Whether people hold a position. Implemented by the HRM module, asked by Organization before it removes one.
 *
 * Runs inside a tenant context. A soft-deleted employee does not count.
 */
interface PositionOccupancy
{
    public function isHeld(string $positionId): bool;
}
