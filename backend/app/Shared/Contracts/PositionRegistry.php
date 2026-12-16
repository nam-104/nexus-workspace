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

    /**
     * The live positions of the workspace with these codes, as code => id; a code nobody has is not in the answer. One
     * query for any number of codes (split inside), no lock.
     *
     * @param  list<string>  $codes
     * @return array<string, string>
     */
    public function idsByCodes(array $codes): array;

    /**
     * The codes of these positions, as id => code; a position that is gone or is not the workspace's is not in the answer.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public function codesByIds(array $ids): array;

    /**
     * Which of these positions are still live, locking them for share in the order of their ids (two imports never wait for
     * each other in turns), as isLiveUnderLock does for one.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function liveIdsUnderLock(array $ids): array;
}
