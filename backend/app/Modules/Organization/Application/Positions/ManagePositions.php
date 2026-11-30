<?php

namespace App\Modules\Organization\Application\Positions;

use App\Modules\Organization\Infrastructure\Persistence\Models\Position;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Contracts\PositionOccupancy;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Creating, changing and deleting the positions of the current workspace. Runs inside the tenant context; the route
 * checks the position.* permission. A position has no structure to protect (no tree, no cap), so nothing takes a lock:
 * the unique index on live codes decides a race, and the loser gets the same 409 as a plain duplicate.
 */
final class ManagePositions
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PositionOccupancy $occupancy,
    ) {}

    public function create(string $name, string $code, int $level): Position
    {
        return DB::transaction(function () use ($name, $code, $level): Position {
            if (Position::query()->where('code', $code)->exists()) {
                throw self::codeTaken($code);
            }

            try {
                $position = Position::query()->create(['name' => $name, 'code' => $code, 'level' => $level]);
            } catch (QueryException $e) {
                throw $e->getCode() === '23505' ? self::codeTaken($code) : $e;
            }

            $this->audit->record('position.created', 'position', $position->id, newValues: ['name' => $name, 'code' => $code, 'level' => $level]);

            return $position;
        });
    }

    /**
     * New name, code and/or level (null leaves the field as it is). Nothing is written, and nothing audited, when no
     * field really changes.
     */
    public function update(Position $position, ?string $name, ?string $code, ?int $level): Position
    {
        return DB::transaction(function () use ($position, $name, $code, $level): Position {
            $old = [];
            $new = [];
            foreach (['name' => $name, 'code' => $code, 'level' => $level] as $field => $value) {
                if ($value !== null && $value !== $position->{$field}) {
                    $old[$field] = $position->{$field};
                    $new[$field] = $value;
                }
            }
            if ($new === []) {
                return $position;
            }

            if (isset($new['code']) && Position::query()->where('code', $new['code'])->whereKeyNot($position->id)->exists()) {
                throw self::codeTaken($new['code']);
            }

            try {
                $position->update($new);
            } catch (QueryException $e) {
                throw $e->getCode() === '23505' && isset($new['code']) ? self::codeTaken($new['code']) : $e;
            }

            $this->audit->record('position.updated', 'position', $position->id, $old, $new);

            return $position;
        });
    }

    /**
     * Soft-deletes a position nobody holds. Its code is free again afterwards. The row is locked for update before
     * anyone is counted: giving an employee this position takes the same row for share (PositionRegistry), so a delete
     * and a gift are one after the other and an employee is never left holding a deleted position. A position that was
     * deleted in the meantime is left alone.
     */
    public function delete(Position $position): void
    {
        DB::transaction(function () use ($position): void {
            $locked = Position::query()->whereKey($position->id)->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }

            if ($this->occupancy->isHeld($locked->id)) {
                throw new BusinessException('position_in_use', 'People still hold this position. Give them another position first.', 409);
            }

            $locked->delete();
            $this->audit->record('position.deleted', 'position', $locked->id, ['name' => $locked->name, 'code' => $locked->code, 'level' => $locked->level]);
        });
    }

    private static function codeTaken(string $code): BusinessException
    {
        return new BusinessException('position_code_taken', "Another position already uses the code [{$code}].", 409);
    }
}
