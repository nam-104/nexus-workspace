<?php

namespace App\Modules\Project\Infrastructure\Services;

use App\Modules\Project\Infrastructure\Persistence\Models\ProjectMember;
use App\Modules\Project\Infrastructure\Persistence\Models\WorkspaceMember;
use App\Shared\Contracts\MemberProfiles;

/**
 * Puts the names on the people of a workspace or a project, those of a page in one statement. Only the name: whoever sees
 * a workspace sees who is in it, but an e-mail address is shown by the member list of the tenant alone (member.view).
 */
final class MemberNames
{
    public function __construct(private readonly MemberProfiles $profiles) {}

    /** @param  array<array-key, WorkspaceMember|ProjectMember>  $members */
    public function put(array $members): void
    {
        $names = $this->of(array_map(fn (WorkspaceMember|ProjectMember $member) => (string) $member->user_id, $members));

        foreach ($members as $member) {
            $member->fullName = $names[(string) $member->user_id] ?? null;
        }
    }

    /**
     * @param  array<array-key, string>  $userIds
     * @return array<string, string> user id => full name
     */
    public function of(array $userIds): array
    {
        return $userIds === [] ? [] : array_map(fn (array $profile) => $profile['full_name'], $this->profiles->profiles(array_values($userIds)));
    }
}
