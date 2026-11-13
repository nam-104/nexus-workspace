<?php

namespace App\Modules\Tenant\Application\Tenants;

/**
 * The workspace a platform administrator has just created, and what became of its first owner.
 */
final readonly class CreatedTenant
{
    public function __construct(
        public string $id,
        public string $name,
        public string $slug,
        public string $status,
        public string $planCode,
        public string $createdAt,
        public string $ownerEmail,
        public bool $ownerIsNew,
    ) {}
}
