<?php

namespace App\Modules\Identity\Infrastructure\Services;

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Shared\Contracts\MemberProfiles;
use Illuminate\Database\Query\Builder;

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

    public function narrowToMatching(Builder $query, string $userIdColumn, string $text): void
    {
        $this->narrow($query, $userIdColumn, $text, ['full_name', 'email']);
    }

    public function narrowToNamed(Builder $query, string $userIdColumn, string $text): void
    {
        $this->narrow($query, $userIdColumn, $text, ['full_name']);
    }

    public function orderByName(Builder $query, string $userIdColumn): void
    {
        $users = (new User)->getTable();
        $query->orderBy(fn (Builder $name) => $name->selectRaw('lower(full_name)')->from($users)->whereColumn("{$users}.id", $userIdColumn));
    }

    /** @param  non-empty-list<string>  $columns  of users, any of which may hold the text */
    private function narrow(Builder $query, string $userIdColumn, string $text, array $columns): void
    {
        // The text is a plain piece of a name or an address: the wildcards of LIKE have no meaning in it.
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($text)).'%';
        $users = (new User)->getTable();

        // EXISTS lets the planner walk the caller's (already narrowed) rows and probe users by primary key, or use the
        // trigram indexes when the text is rare. users is global and has no tenant column: this only removes rows.
        $query->whereExists(fn (Builder $accounts) => $accounts
            ->selectRaw('1')
            ->from($users)
            ->whereColumn("{$users}.id", $userIdColumn)
            ->where(function (Builder $match) use ($users, $columns, $like): void {
                foreach ($columns as $column) {
                    $match->orWhere("{$users}.{$column}", 'ilike', $like);
                }
            }));
    }
}
