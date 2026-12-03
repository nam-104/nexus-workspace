<?php

namespace App\Modules\Tenant\Application\Invitations;

/**
 * What the person who accepted an invitation is told about the workspace they joined.
 */
final readonly class AcceptedInvitation
{
    public function __construct(public string $tenantId, public string $name, public string $slug) {}
}
