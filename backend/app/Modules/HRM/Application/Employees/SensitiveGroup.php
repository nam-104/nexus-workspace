<?php

namespace App\Modules\HRM\Application\Employees;

/**
 * The groups of confidential employee fields, each guarded by its own pair of permissions
 * (employee.<group>.view / employee.<group>.update, docs/security/security-policy.md, mục 2).
 */
enum SensitiveGroup: string
{
    case Salary = 'salary';
    case Contract = 'contract';
    case PersonalData = 'personal_data';

    /**
     * @return list<string> the fields of the group, as the API names them
     */
    public function fields(): array
    {
        return match ($this) {
            self::Salary => ['salary'],
            self::Contract => ['contract'],
            self::PersonalData => ['national_id', 'date_of_birth', 'address', 'bank_account'],
        };
    }

    public function viewPermission(): string
    {
        return 'employee.'.$this->value.'.view';
    }

    public function updatePermission(): string
    {
        return 'employee.'.$this->value.'.update';
    }

    public static function forField(string $field): ?self
    {
        foreach (self::cases() as $group) {
            if (in_array($field, $group->fields(), true)) {
                return $group;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function allFields(): array
    {
        return array_merge(...array_map(fn (self $group): array => $group->fields(), self::cases()));
    }
}
