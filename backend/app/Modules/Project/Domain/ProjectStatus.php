<?php

namespace App\Modules\Project\Domain;

/**
 * The statuses of a project and the moves between them (P3-02). Archiving is not one of the moves: any status but
 * ARCHIVED can be archived, and restoring goes back to the status it was archived from.
 *
 *     PLANNED -> ACTIVE
 *     ACTIVE -> ON_HOLD | COMPLETED
 *     ON_HOLD -> ACTIVE
 *     COMPLETED -> ACTIVE (opened again)
 */
final class ProjectStatus
{
    public const PLANNED = 'PLANNED';

    public const ACTIVE = 'ACTIVE';

    public const ON_HOLD = 'ON_HOLD';

    public const COMPLETED = 'COMPLETED';

    public const ARCHIVED = 'ARCHIVED';

    /** What a status can be moved to with a status change (not archive or restore). */
    public const MOVES = [
        self::PLANNED => [self::ACTIVE],
        self::ACTIVE => [self::ON_HOLD, self::COMPLETED],
        self::ON_HOLD => [self::ACTIVE],
        self::COMPLETED => [self::ACTIVE],
    ];

    /** The statuses a status change can ask for: ARCHIVED goes through archive. */
    public const MOVABLE_TO = [self::PLANNED, self::ACTIVE, self::ON_HOLD, self::COMPLETED];

    public static function canMove(string $from, string $to): bool
    {
        return in_array($to, self::MOVES[$from] ?? [], true);
    }
}
