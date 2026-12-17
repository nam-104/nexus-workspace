<?php

namespace App\Modules\HRM\Application\Exports;

use App\Modules\HRM\Application\Employees\EmployeeSearch;
use App\Modules\HRM\Application\Employees\SensitiveGroup;
use App\Modules\HRM\Application\Imports\EmployeeImportColumns;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\DepartmentRegistry;
use App\Shared\Contracts\PermissionChecker;
use App\Shared\Contracts\PositionRegistry;
use App\Shared\Contracts\ScopeColumns;
use App\Shared\Contracts\SensitiveDataAccess;
use App\Shared\Exceptions\BusinessException;
use App\Shared\Support\Csv\CsvWriter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The employees of the list (the same filters, search and orders, and above all the same scope of employee.view) as a CSV
 * file with the columns an import reads back. It is built whole, in memory, before anything is answered, so that the audit
 * is written first: when it cannot be written the request fails and nobody gets the file.
 *
 * A confidential group has its columns in the file only for a person who holds its view permission at all, and a row has
 * them filled only when the scope of that permission reaches the employee of the row (the other cells stay empty), as in
 * the response of the API. Which fields were disclosed, and for whom, goes to the audit log like any other read of them.
 */
final class ExportEmployees
{
    public function __construct(
        private readonly DataScopeFilter $scope,
        private readonly EmployeeSearch $search,
        private readonly PermissionChecker $permissions,
        private readonly SensitiveDataAccess $access,
        private readonly DepartmentRegistry $departments,
        private readonly PositionRegistry $positions,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return string the file, with its byte order mark
     *
     * @throws AuthorizationException when the person may not export or may not see employees
     * @throws BusinessException export_too_large (422)
     */
    public function export(Request $request): string
    {
        $userId = (string) $request->user()?->getAuthIdentifier();
        if (! $this->permissions->allows($userId, 'employee.export') || ! $this->permissions->allows($userId, 'employee.view')) {
            throw new AuthorizationException;
        }

        Validator::make($request->query(), ['filter.department_id' => ['uuid']])->validate();

        $query = Employee::query();
        $this->scope->apply($query, $request, 'employee.view', ScopeColumns::employees());
        $input = $this->search->apply($query, $request);
        EmployeeSearch::listing()->apply($query, $input);

        $max = (int) config('imports.export_max_rows');
        $count = (clone $query)->reorder()->count();
        if ($count > $max) {
            throw new BusinessException('export_too_large', 'There are more employees than one export holds. Narrow the filters.', 422, ['limit' => $max, 'count' => $count]);
        }

        $groups = array_values(array_filter(SensitiveGroup::cases(), fn (SensitiveGroup $group): bool => $this->permissions->allows($userId, $group->viewPermission())));
        $columns = EmployeeImportColumns::forGroups($groups);

        /** @var array<string, list<string>> $disclosed employee id => the confidential fields of the row */
        $disclosed = [];
        $body = CsvWriter::toString(function (CsvWriter $csv) use ($query, $count, $columns, $groups, $request, &$disclosed): void {
            $csv->write($columns);

            $chunk = (int) config('imports.chunk');
            for ($offset = 0; $offset < $count; $offset += $chunk) {
                $rows = (clone $query)->offset($offset)->limit($chunk)->get();
                if ($rows->isEmpty()) {
                    break;
                }

                $departmentIds = [];
                $positionIds = [];
                foreach ($rows as $employee) {
                    if ($employee->department_id !== null) {
                        $departmentIds[$employee->department_id] = $employee->department_id;
                    }
                    if ($employee->position_id !== null) {
                        $positionIds[$employee->position_id] = $employee->position_id;
                    }
                }
                $departments = $this->departments->codesByIds(array_values($departmentIds));
                $positions = $this->positions->codesByIds(array_values($positionIds));

                foreach ($rows as $employee) {
                    $reached = array_values(array_filter($groups, fn (SensitiveGroup $group): bool => $this->access->allows($request, $group->viewPermission(), $employee)));
                    if ($reached !== []) {
                        $disclosed[$employee->id] = array_merge(...array_map(fn (SensitiveGroup $group): array => $group->fields(), $reached));
                    }

                    $csv->write(array_map(fn (string $column): mixed => $this->cell($employee, $column, $reached, $departments, $positions), $columns));
                }
            }
        });

        $this->record($request, $columns, $count, $disclosed);

        return $body;
    }

    /**
     * @param  list<SensitiveGroup>  $reached  the groups the person may see of this employee
     * @param  array<string, string>  $departments  id => code
     * @param  array<string, string>  $positions  id => code
     */
    private function cell(Employee $employee, string $column, array $reached, array $departments, array $positions): mixed
    {
        $group = EmployeeImportColumns::groupOf($column);
        if ($group !== null && ! in_array($group, $reached, true)) {
            return null;
        }

        return match ($column) {
            'department_code' => $employee->department_id === null ? null : ($departments[$employee->department_id] ?? null),
            'position_code' => $employee->position_id === null ? null : ($positions[$employee->position_id] ?? null),
            'joined_date' => $employee->joined_date?->toDateString(),
            'salary' => $employee->salary['amount'] ?? null,
            'salary_currency' => $employee->salary['currency'] ?? null,
            'contract_type' => $employee->contract['type'] ?? null,
            'contract_start_date' => $employee->contract['start_date'] ?? null,
            'contract_end_date' => $employee->contract['end_date'] ?? null,
            default => $employee->getAttribute($column),
        };
    }

    /**
     * What went into the file: how many employees, which columns, which filters (their names, never what was looked for) and,
     * when confidential fields were disclosed, one entry of the same shape as the one of a list.
     *
     * @param  list<string>  $columns
     * @param  array<string, list<string>>  $disclosed
     */
    private function record(Request $request, array $columns, int $count, array $disclosed): void
    {
        $filter = $request->query('filter');
        $sort = $request->query('sort');

        $this->audit->record('employee.exported', 'employee', null, newValues: [
            'count' => $count,
            'columns' => $columns,
            'filters' => is_array($filter) ? array_map('strval', array_keys($filter)) : [],
            'sort' => is_string($sort) ? $sort : null,
        ]);

        if ($disclosed === []) {
            return;
        }

        $fields = array_values(array_unique(array_merge(...array_values($disclosed))));
        sort($fields);

        $this->audit->record('employee.confidential_read', 'employee', null, newValues: [
            'fields' => $fields,
            'employee_ids' => array_map('strval', array_keys($disclosed)),
            'count' => count($disclosed),
            'export' => true,
        ]);
    }
}
