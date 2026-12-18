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
        // Why a suspended member is suspended: EMPLOYEE_TERMINATED when their employee left, null for one suspended by hand (and for any member not suspended).
        public ?string $suspensionReason,
        public bool $isOwner,
        public ?string $employeeId,
        public Carbon $joinedAt,
        public array $roles,
    ) {}
}
