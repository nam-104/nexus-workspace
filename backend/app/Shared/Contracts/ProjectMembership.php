<?php

namespace App\Shared\Contracts;

/**
 * Which projects a person reaches with the PARTICIPANT data scope. Implemented by the Project module.
 *
 * A person reaches a project they are an active member of, and every project of a project workspace they are an active
 * OWNER of. Runs inside a tenant context; without one nothing is found. A soft-deleted project, or one of a soft-deleted
 * workspace, counts for nobody, and neither does a person whose tenant membership is not ACTIVE or is soft-deleted. Called
 * on every request that narrows a table of projects by PARTICIPANT; the answers are never cached across requests, so
 * taking someone out of a project, or out of the owners of its workspace, takes effect on their next request.
 */
interface ProjectMembership
{
    /**
     * The projects a user reaches, in one statement. Unknown user, no project: an empty list.
     *
     * @return list<string>
     */
    public function projectIdsOf(string $userId): array;
}
