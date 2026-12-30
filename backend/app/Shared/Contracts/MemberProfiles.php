<?php

namespace App\Shared\Contracts;

use Illuminate\Database\Query\Builder;

/**
 * What the Identity module tells other modules about accounts they already know the ids of (the members of a workspace),
 * so the member list can show a name and an e-mail without reading the users table.
 */
interface MemberProfiles
{
    /**
     * The profile of each account that exists, by id. An unknown id is simply missing from the answer.
     *
     * @param  list<string>  $userIds
     * @return array<string, array{id: string, full_name: string, email: string}>
     */
    public function profiles(array $userIds): array;

    /**
     * Narrows a query over memberships to the accounts whose name or e-mail contains the text (case does not matter). The
     * caller names the column that holds the account id; the condition only removes rows, it never adds any.
     *
     * @param  string  $userIdColumn  the account id column of the caller's query, with its table (for example tenant_users.user_id)
     */
    public function narrowToMatching(Builder $query, string $userIdColumn, string $text): void;

    /**
     * narrowToMatching() by the name alone, for a caller who may see names but not e-mail addresses: a match on an address
     * would tell them what it is.
     */
    public function narrowToNamed(Builder $query, string $userIdColumn, string $text): void;

    /** Orders a query over memberships by the name of the account, whatever its letter case. */
    public function orderByName(Builder $query, string $userIdColumn): void;
}
