<?php

namespace App\Modules\HRM\Application\Employees;

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Contracts\SensitiveDataAccess;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Http\Request;

/**
 * Refuses, with 403 for the whole request, a body that names a confidential field the caller may not write
 * (docs/plan/p2-03-employees-ke-hoach.md, 4.4). The decision is by the presence of the key, never by its value, and it
 * is taken before the data is validated: someone who may not touch a field learns nothing about it from a 422, and no
 * field is dropped without a word.
 *
 * The permission has to reach the employee as they are and, when the body moves them to another department, as they
 * would be after the move: otherwise a narrow scope could write salaries of people outside it by moving them first or
 * by moving them back. For a new employee the caller passes one that is not saved yet, with the department of the body.
 */
final class EmployeeFieldGuard
{
    public function __construct(private readonly SensitiveDataAccess $access) {}

    /**
     * @param  array<string, mixed>  $body
     *
     * @throws BusinessException 403 forbidden, details.fields = the fields that were refused
     */
    public function assertMayWrite(Request $request, array $body, Employee $target): void
    {
        $afterMove = null;
        if (array_key_exists('department_id', $body) && (is_string($body['department_id']) ? $body['department_id'] : null) !== $target->department_id) {
            $afterMove = clone $target;
            $afterMove->department_id = is_string($body['department_id']) ? $body['department_id'] : null;
        }

        $refused = [];
        foreach ($body as $field => $_) {
            $group = SensitiveGroup::forField((string) $field);
            if ($group === null) {
                continue;
            }

            $permission = $group->updatePermission();
            if (! $this->access->allows($request, $permission, $target) || ($afterMove !== null && ! $this->access->allows($request, $permission, $afterMove))) {
                $refused[] = (string) $field;
            }
        }

        if ($refused !== []) {
            throw new BusinessException('forbidden', 'This action is not permitted.', 403, ['fields' => $refused]);
        }
    }
}
