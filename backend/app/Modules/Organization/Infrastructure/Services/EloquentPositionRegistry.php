<?php

namespace App\Modules\Organization\Infrastructure\Services;

use App\Modules\Organization\Infrastructure\Persistence\Models\Position;
use App\Shared\Contracts\PositionRegistry;

class EloquentPositionRegistry implements PositionRegistry
{
    /** How many codes or ids one query takes: far below the limit of bound parameters. */
    private const CHUNK = 1000;

    public function isLiveUnderLock(string $positionId): bool
    {
        // FOR SHARE waits for a delete in progress (FOR UPDATE) and blocks one that starts later until we commit.
        // SoftDeletes leaves out the removed ones; TenantScope and RLS narrow to the workspace.
        return Position::query()->whereKey($positionId)->sharedLock()->first(['id']) !== null;
    }

    public function idsByCodes(array $codes): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($codes)), self::CHUNK) as $chunk) {
            foreach (Position::query()->whereIn('code', $chunk)->pluck('id', 'code') as $code => $id) {
                $found[(string) $code] = (string) $id;
            }
        }

        return $found;
    }

    public function codesByIds(array $ids): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::CHUNK) as $chunk) {
            foreach (Position::query()->whereIn('id', $chunk)->pluck('code', 'id') as $id => $code) {
                $found[(string) $id] = (string) $code;
            }
        }

        return $found;
    }

    public function liveIdsUnderLock(array $ids): array
    {
        $live = [];
        // In the order of the ids: two imports that lock the same positions take them in the same order.
        foreach (array_chunk(collect($ids)->unique()->sort()->values()->all(), self::CHUNK) as $chunk) {
            foreach (Position::query()->whereIn('id', $chunk)->orderBy('id')->sharedLock()->pluck('id') as $id) {
                $live[] = (string) $id;
            }
        }

        return $live;
    }
}
