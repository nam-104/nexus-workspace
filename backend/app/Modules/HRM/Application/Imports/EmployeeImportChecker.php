<?php

namespace App\Modules\HRM\Application\Imports;

use App\Modules\HRM\Domain\EmployeeRules;
use App\Modules\HRM\Domain\NationalIdNormalizer;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\DepartmentRegistry;
use App\Shared\Contracts\PositionRegistry;
use App\Shared\MultiTenancy\TenantContext;
use App\Shared\Security\Hashing\BlindIndex;
use App\Shared\Support\Csv\CsvDocument;
use App\Shared\Support\Normalizers\EmailNormalizer;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;

/**
 * Checks a whole file of employees before anything is written, with the rules of the API (EmployeeRules) and what the API
 * checks one record at a time done for all the rows at once: the codes of departments and positions are looked up once, the
 * codes, emails and ID numbers that are already taken are looked up a chunk at a time (WHERE IN), and the scope of the person
 * who imports is asked once for each department the file names, not once for each row.
 *
 * - A row needs as many cells as the header has columns.
 * - The department of a row has to lie in the scope of employee.create of that person (a row with no department needs the
 *   whole workspace), and a confidential column is filled only where employee.*.update covers that department.
 * - A code, an email (whatever its case) or an ID number twice in the file, or already used by a live employee of the
 *   workspace, is an error on the row that comes later or on the row of the file.
 *
 * The errors are returned, never thrown, and never hold a value of the file.
 */
final class EmployeeImportChecker
{
    private const CHUNK = 500;

    public function __construct(
        private readonly DepartmentRegistry $departments,
        private readonly PositionRegistry $positions,
        private readonly DataScopeFilter $scope,
        private readonly BlindIndex $blind,
        private readonly TenantContext $context,
        private readonly ValidationFactory $validators,
    ) {}

    public function check(CsvDocument $document, string $actorId): EmployeeImportPlan
    {
        $errors = [];
        $mapped = [];
        $groupsUsed = [];

        foreach ($document->rows as $number => $cells) {
            $row = $this->map($document->headers, $cells);
            foreach ($row['errors'] as [$column, $code]) {
                $errors[] = ['row' => $number, 'column' => $column, 'code' => $code];
            }
            if ($row['errors'] === []) {
                $mapped[$number] = $row;
            }
        }

        $rules = array_diff_key(EmployeeRules::for(true), ['department_id' => 1, 'position_id' => 1]);
        foreach ($mapped as $number => $row) {
            foreach ($this->broken($row['data'], $rules) as [$column, $code]) {
                $errors[] = ['row' => $number, 'column' => $column, 'code' => $code];
                unset($mapped[$number]);
            }
        }

        $departmentIds = $this->departments->idsByCodes(array_values(array_unique(array_filter(array_column($mapped, 'department')))));
        $positionIds = $this->positions->idsByCodes(array_values(array_unique(array_filter(array_column($mapped, 'position')))));
        $covered = [];

        foreach ($mapped as $number => $row) {
            // A code that names nothing is an error; a row with no code has no department (or position).
            $departmentKnown = $row['department'] === null || isset($departmentIds[$row['department']]);
            $positionKnown = $row['position'] === null || isset($positionIds[$row['position']]);
            $departmentId = $row['department'] === null ? null : ($departmentIds[$row['department']] ?? null);
            $positionId = $row['position'] === null ? null : ($positionIds[$row['position']] ?? null);
            $bad = false;

            if (! $departmentKnown) {
                $errors[] = ['row' => $number, 'column' => 'department_code', 'code' => 'department_not_found'];
                $bad = true;
            }
            if (! $positionKnown) {
                $errors[] = ['row' => $number, 'column' => 'position_code', 'code' => 'position_not_found'];
                $bad = true;
            }
            if ($departmentKnown) {
                foreach ($this->outOfScope($actorId, $departmentId, $row['groups'], $covered) as [$column, $code]) {
                    $errors[] = ['row' => $number, 'column' => $column, 'code' => $code];
                    $bad = true;
                }
            }
            foreach ($row['groups'] as $group => $column) {
                $groupsUsed[$group] = true;
            }

            if ($bad) {
                unset($mapped[$number]);

                continue;
            }
            $mapped[$number]['department_id'] = $departmentId;
            $mapped[$number]['position_id'] = $positionId;
        }

        foreach ($this->taken($mapped) as [$number, $column, $code]) {
            $errors[] = ['row' => $number, 'column' => $column, 'code' => $code];
            unset($mapped[$number]);
        }

        usort($errors, fn (array $a, array $b): int => [$a['row'], (string) $a['column'], $a['code']] <=> [$b['row'], (string) $b['column'], $b['code']]);
        $total = count($errors);
        $rows = [];
        if ($total === 0) {
            foreach ($mapped as $number => $row) {
                $rows[] = ['row' => $number, 'attributes' => $this->attributes($row)];
            }
        }

        return new EmployeeImportPlan(count($document->rows), $rows, array_slice($errors, 0, (int) config('imports.max_errors')), $total, array_keys($groupsUsed));
    }

    /**
     * One row of the file as the fields of an employee, and what is wrong with the way it is laid out.
     *
     * @param  list<string>  $headers
     * @param  list<string>  $cells
     * @return array{data: array<string, mixed>, department: string|null, position: string|null, groups: array<string, string>, errors: list<array{0: string|null, 1: string}>, department_id?: string|null, position_id?: string|null}
     */
    private function map(array $headers, array $cells): array
    {
        $empty = ['data' => [], 'department' => null, 'position' => null, 'groups' => [], 'errors' => []];
        if (count($cells) !== count($headers)) {
            $empty['errors'][] = [null, 'wrong_cell_count'];

            return $empty;
        }

        $cell = [];
        foreach ($headers as $index => $column) {
            $value = trim($cells[$index]);
            $cell[$column] = $value === '' ? null : $value;
        }

        $row = $empty;
        $row['data'] = [
            'employee_code' => $cell['employee_code'] ?? null,
            'full_name' => $cell['full_name'] ?? null,
            'email' => $cell['email'] ?? null,
            'phone' => $cell['phone'] ?? null,
            'joined_date' => $cell['joined_date'] ?? null,
            'national_id' => $cell['national_id'] ?? null,
            'date_of_birth' => $cell['date_of_birth'] ?? null,
            'address' => $cell['address'] ?? null,
            'bank_account' => $cell['bank_account'] ?? null,
            'salary' => null,
            'contract' => null,
        ];
        $row['department'] = isset($cell['department_code']) ? strtoupper($cell['department_code']) : null;
        $row['position'] = isset($cell['position_code']) ? strtoupper($cell['position_code']) : null;

        if (isset($cell['salary']) || isset($cell['salary_currency'])) {
            if (! isset($cell['salary'])) {
                $row['errors'][] = ['salary', 'required'];
            } elseif (preg_match('/^\d{1,15}$/', $cell['salary']) !== 1) {
                $row['errors'][] = ['salary', 'invalid_format'];
            } else {
                $row['data']['salary'] = ['amount' => (int) $cell['salary'], 'currency' => strtoupper($cell['salary_currency'] ?? 'VND')];
            }
        }
        if (isset($cell['contract_type']) || isset($cell['contract_start_date']) || isset($cell['contract_end_date'])) {
            foreach (['contract_type', 'contract_start_date'] as $required) {
                if (! isset($cell[$required])) {
                    $row['errors'][] = [$required, 'required'];
                }
            }
            $row['data']['contract'] = array_filter(['type' => $cell['contract_type'] ?? null, 'start_date' => $cell['contract_start_date'] ?? null, 'end_date' => $cell['contract_end_date'] ?? null], fn (?string $v): bool => $v !== null);
        }

        foreach ($cell as $column => $value) {
            $group = EmployeeImportColumns::groupOf($column);
            if ($value !== null && $group !== null) {
                $row['groups'][$group->value] ??= $column;
            }
        }

        return $row;
    }

    /**
     * What the rules of the API say is wrong with a row.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, list<mixed>>  $rules
     * @return list<array{0: string|null, 1: string}>
     */
    private function broken(array $data, array $rules): array
    {
        $validator = $this->validators->make($data, $rules);
        if (! $validator->fails()) {
            return [];
        }

        $found = [];
        foreach ($validator->failed() as $attribute => $failures) {
            foreach (array_keys($failures) as $rule) {
                $code = self::codeOf((string) $rule);
                $found[EmployeeImportColumns::columnOf($attribute).'|'.$code] = [EmployeeImportColumns::columnOf($attribute), $code];
            }
        }

        return array_values($found);
    }

    private static function codeOf(string $rule): string
    {
        return match ($rule) {
            'Required', 'RequiredArrayKeys' => 'required',
            'Max' => 'too_long',
            'Min', 'Before', 'AfterOrEqual' => 'out_of_range',
            default => 'invalid_format',
        };
    }

    /**
     * The errors of a row whose department the person who imports may not give, or whose confidential columns they may not fill,
     * asking the scope once for each department and each group.
     *
     * @param  array<string, string>  $groups  group => the first column of the row that has a value in it
     * @param  array<string, bool>  $covered
     * @return list<array{0: string|null, 1: string}>
     */
    private function outOfScope(string $actorId, ?string $departmentId, array $groups, array &$covered): array
    {
        $errors = [];
        $target = new Employee(['department_id' => $departmentId]);
        $key = $departmentId ?? '-';

        $covered['create:'.$key] ??= $this->scope->coversForUser($actorId, 'employee.create', $target);
        if (! $covered['create:'.$key]) {
            $errors[] = ['department_code', 'department_out_of_scope'];
        }

        foreach ($groups as $group => $column) {
            $permission = 'employee.'.$group.'.update';
            $covered[$permission.':'.$key] ??= $this->scope->coversForUser($actorId, $permission, $target);
            if (! $covered[$permission.':'.$key]) {
                $errors[] = [$column, 'column_not_permitted'];
            }
        }

        return $errors;
    }

    /**
     * The codes, emails and ID numbers that are used twice in the file or by an employee that already exists, as
     * [row, column, code], for the rows that are left.
     *
     * @param  array<int, array<string, mixed>>  $mapped
     * @return list<array{0: int, 1: string, 2: string}>
     */
    private function taken(array $mapped): array
    {
        $found = [];
        $seen = ['employee_code' => [], 'email' => [], 'national_id' => []];
        $keys = ['employee_code' => [], 'email' => [], 'national_id' => []];

        foreach ($mapped as $number => $row) {
            $values = [
                'employee_code' => $row['data']['employee_code'],
                'email' => EmailNormalizer::normalize((string) $row['data']['email']),
                'national_id' => $row['data']['national_id'] === null ? null : NationalIdNormalizer::normalize($row['data']['national_id']),
            ];
            foreach ($values as $column => $value) {
                if ($value === null) {
                    continue;
                }
                if (isset($seen[$column][$value])) {
                    $found[] = [$number, $column, 'duplicate_in_file'];

                    continue;
                }
                $seen[$column][$value] = true;
                $keys[$column][$column === 'national_id' ? $this->blind->compute('employees.national_id', (string) $this->context->current(), $value) : $value][] = $number;
            }
        }

        // PHP turns a key such as "1001" into an int, and the column is a varchar.
        foreach (array_chunk(array_map('strval', array_keys($keys['employee_code'])), self::CHUNK) as $chunk) {
            foreach (Employee::query()->whereIn('employee_code', $chunk)->pluck('employee_code') as $code) {
                foreach ($keys['employee_code'][$code] as $number) {
                    $found[] = [$number, 'employee_code', 'already_exists'];
                }
            }
        }
        foreach (array_chunk(array_keys($keys['email']), self::CHUNK) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            foreach (Employee::query()->whereRaw("lower(email) in ({$marks})", $chunk)->pluck('email') as $email) {
                foreach ($keys['email'][mb_strtolower((string) $email)] ?? [] as $number) {
                    $found[] = [$number, 'email', 'already_exists'];
                }
            }
        }
        foreach (array_chunk(array_keys($keys['national_id']), self::CHUNK) as $chunk) {
            foreach (Employee::query()->whereIn('national_id_index', $chunk)->pluck('national_id_index') as $index) {
                foreach ($keys['national_id'][$index] as $number) {
                    $found[] = [$number, 'national_id', 'already_exists'];
                }
            }
        }

        return $found;
    }

    /**
     * The fields of a row that is fit to be written.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function attributes(array $row): array
    {
        $data = array_filter($row['data'], fn (mixed $value): bool => $value !== null);
        $data['email'] = EmailNormalizer::normalize($data['email']);
        if (isset($data['national_id'])) {
            $data['national_id'] = NationalIdNormalizer::normalize($data['national_id']);
        }
        $data['department_id'] = $row['department_id'] ?? null;
        $data['position_id'] = $row['position_id'] ?? null;

        return $data;
    }
}
