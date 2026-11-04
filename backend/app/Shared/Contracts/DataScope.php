<?php

namespace App\Shared\Contracts;

/**
 * How much data a permission reaches (role_permissions.data_scope), from the narrowest to the widest.
 * Business modules filter their queries by it; the values match the CHECK constraint of the column.
 */
enum DataScope: string
{
    case Own = 'OWN';
    case Participant = 'PARTICIPANT';
    case Team = 'TEAM';
    case Department = 'DEPARTMENT';
    case Tenant = 'TENANT';

    /** Position from narrow (1) to wide (5). */
    public function rank(): int
    {
        return match ($this) {
            self::Own => 1,
            self::Participant => 2,
            self::Team => 3,
            self::Department => 4,
            self::Tenant => 5,
        };
    }

    public function covers(self $other): bool
    {
        return $this->rank() >= $other->rank();
    }

    /**
     * The widest of the given scopes: a person holding several roles gets the widest reach of any of them.
     */
    public static function widest(self $first, self ...$others): self
    {
        $widest = $first;

        foreach ($others as $scope) {
            if ($scope->rank() > $widest->rank()) {
                $widest = $scope;
            }
        }

        return $widest;
    }
}
