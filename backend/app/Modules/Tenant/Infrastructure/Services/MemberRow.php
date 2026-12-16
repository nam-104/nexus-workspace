<?php

namespace App\Modules\Tenant\Infrastructure\Services;

use Illuminate\Support\Carbon;

/**
 * One line of the member list: the membership of this module joined with the profile (Identity) and the roles
 * (Authorization) that the other modules gave through their contracts.
 */
final readonly class MemberRow
{
    /**
     * @param  list<array{id: string, name: string, code: string}>  $roles
     */
    public function __construct(
        public string $userId,
        public string $fullName,
        public string $email,
        public string $membershipStatus,
        public bool $isOwner,
        public ?string $employeeId,
        public Carbon $joinedAt,
        public array $roles,
    ) {}
}
