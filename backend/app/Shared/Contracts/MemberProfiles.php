<?php

namespace App\Shared\Contracts;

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
     * The ids, among the given ones, of the accounts whose name or e-mail contains the text (case does not matter).
     *
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public function matching(array $userIds, string $text): array;
}
