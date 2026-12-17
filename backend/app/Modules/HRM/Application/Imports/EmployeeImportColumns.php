<?php

namespace App\Modules\HRM\Application\Imports;

use App\Modules\HRM\Application\Employees\SensitiveGroup;

/**
 * The columns of a file of employees, and which of them are confidential. The names are the ones of the API, with the
 * department and the position given by their code (a person who keeps the file does not know ids) and the nested fields
 * (salary, contract) spread over columns.
 */
final class EmployeeImportColumns
{
    /** Without these a row is not an employee. */
    public const array REQUIRED = ['employee_code', 'full_name', 'email'];

    /** Not confidential. */
    public const array PLAIN = ['employee_code', 'full_name', 'email', 'phone', 'joined_date', 'department_code', 'position_code'];

    /** @var array<string, SensitiveGroup> */
    private const array SENSITIVE = [
        'salary' => SensitiveGroup::Salary,
        'salary_currency' => SensitiveGroup::Salary,
        'contract_type' => SensitiveGroup::Contract,
        'contract_start_date' => SensitiveGroup::Contract,
        'contract_end_date' => SensitiveGroup::Contract,
        'national_id' => SensitiveGroup::PersonalData,
        'date_of_birth' => SensitiveGroup::PersonalData,
        'address' => SensitiveGroup::PersonalData,
        'bank_account' => SensitiveGroup::PersonalData,
    ];

    /** The column of the file that an attribute of the rules (salary.amount, contract.type) is read from. */
    private const array COLUMN_OF = [
        'salary.amount' => 'salary',
        'salary.currency' => 'salary_currency',
        'salary' => 'salary',
        'contract.type' => 'contract_type',
        'contract.start_date' => 'contract_start_date',
        'contract.end_date' => 'contract_end_date',
        'contract' => 'contract_type',
        'department_id' => 'department_code',
        'position_id' => 'position_code',
    ];

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [...self::PLAIN, ...array_keys(self::SENSITIVE)];
    }

    /**
     * The columns of a file with the plain columns and the confidential ones of these groups only, in the order of all():
     * the columns of an export, which are the ones an import reads back.
     *
     * @param  list<SensitiveGroup>  $groups
     * @return list<string>
     */
    public static function forGroups(array $groups): array
    {
        return array_values(array_filter(
            self::all(),
            fn (string $column): bool => ($group = self::groupOf($column)) === null || in_array($group, $groups, true),
        ));
    }

    /**
     * @param  list<string>  $headers
     * @return list<string> the columns of the header that the import does not know
     */
    public static function unknown(array $headers): array
    {
        return array_values(array_diff($headers, self::all()));
    }

    /**
     * @param  list<string>  $headers
     * @return list<string>
     */
    public static function missing(array $headers): array
    {
        return array_values(array_diff(self::REQUIRED, $headers));
    }

    /** The confidential group a column belongs to, or null for a column that is not confidential. */
    public static function groupOf(string $column): ?SensitiveGroup
    {
        return self::SENSITIVE[$column] ?? null;
    }

    /**
     * The confidential groups that a header names.
     *
     * @param  list<string>  $headers
     * @return list<SensitiveGroup>
     */
    public static function groupsIn(array $headers): array
    {
        $groups = [];
        foreach ($headers as $column) {
            $group = self::groupOf($column);
            if ($group !== null) {
                $groups[$group->value] = $group;
            }
        }

        return array_values($groups);
    }

    public static function columnOf(string $attribute): string
    {
        return self::COLUMN_OF[$attribute] ?? $attribute;
    }
}
