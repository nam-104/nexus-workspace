<?php

namespace App\Shared\Contracts;

/**
 * Which project workspaces a person is a member of, for the PARTICIPANT data scope. Implemented by the Project module.
 *
 * Runs inside a tenant context; without one nothing is found. A soft-deleted workspace counts for nobody, and neither
 * does a member whose tenant membership is not ACTIVE (suspended, invited only) or is soft-deleted: the row in
 * workspace_members stays, the answer skips it. Called on every request that narrows by PARTICIPANT; the answers are
 * never cached across requests, so removing someone from a workspace takes effect on their next request.
 */
interface WorkspaceMembership
{
    /**
     * The workspaces a user is an active member of, one statement. Unknown user, no workspace: an empty list.
     *
     * @return list<string>
     */
    public function workspaceIdsOf(string $userId): array;
}
