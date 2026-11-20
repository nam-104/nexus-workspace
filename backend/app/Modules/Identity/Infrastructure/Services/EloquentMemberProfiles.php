<?php

namespace App\Modules\Identity\Infrastructure\Services;

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Shared\Contracts\MemberProfiles;

class EloquentMemberProfiles implements MemberProfiles
{
    /** Ids per query, so a large workspace does not build one enormous IN list. */
    private const CHUNK = 1000;

    public function profiles(array $userIds): array
    {
        $found = [];

        foreach (array_chunk($userIds, self::CHUNK) as $chunk) {
            foreach (User::query()->whereIn('id', $chunk)->get(['id', 'full_name', 'email']) as $user) {
                $found[(string) $user->id] = ['id' => (string) $user->id, 'full_name' => $user->full_name, 'email' => $user->email];
            }
        }

        return $found;
    }

    public function matching(array $userIds, string $text): array
    {
        // The text is a plain piece of a name or an address: the wildcards of LIKE have no meaning in it.
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($text)).'%';
        $matching = [];

        foreach (array_chunk($userIds, self::CHUNK) as $chunk) {
            $ids = User::query()
                ->whereIn('id', $chunk)
                ->where(fn ($query) => $query->where('full_name', 'ilike', $like)->orWhere('email', 'ilike', $like))
                ->pluck('id');

            foreach ($ids as $id) {
                $matching[] = (string) $id;
            }
        }

        return $matching;
    }
}
