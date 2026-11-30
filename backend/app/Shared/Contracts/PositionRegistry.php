<?php

namespace App\Shared\Contracts;

/**
 * Whether a position can still be given to an employee. Implemented by the Organization module, asked by HRM when it
 * sets an employee's position.
 *
 * Runs inside a tenant context and inside the transaction that writes the employee. It locks the position row for
 * share (FOR SHARE) and then looks at it, while deleting a position locks the same row for update before it counts
 * who holds it: one waits for the other, so a position is never deleted from under an employee who was just given it.
 */
interface PositionRegistry
{
    public function isLiveUnderLock(string $positionId): bool;
}
