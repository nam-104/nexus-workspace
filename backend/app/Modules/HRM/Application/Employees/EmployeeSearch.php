<?php

namespace App\Modules\HRM\Application\Employees;

use App\Modules\HRM\Domain\NationalIdNormalizer;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\PermissionChecker;
use App\Shared\Contracts\ScopeColumns;
use App\Shared\Database\Query\ListQuery;
use App\Shared\MultiTenancy\TenantContext;
use App\Shared\Security\Hashing\BlindIndex;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The filters of the employee list that are not a plain equality: `filter[q]` (a search in name, code and email) and
 * `filter[national_id]` (an exact lookup through the blind index). Both only narrow the query, which the scope of
 * employee.view has already narrowed.
 *
 * The lookup by national id also needs employee.personal_data.view (403 without it, like a write of a confidential
 * field) and is narrowed by the scope of that permission too. Otherwise someone who sees every employee but the
 * personal data of one department could search for an id and learn from the answer that the employee outside it carries
 * that id, though the field itself is not shown: a result a lookup should not give is the same empty list as for an id
 * that nobody has.
 */
final class EmployeeSearch
{
    private const MAX_QUERY = 100;

    public function __construct(
        private readonly DataScopeFilter $scope,
        private readonly PermissionChecker $permissions,
        private readonly BlindIndex $index,
        private readonly TenantContext $context,
    ) {}

    /** The filters and the orders that the list of employees and its export both allow. */
    public static function listing(): ListQuery
    {
        return new ListQuery(
            sortable: ['full_name' => 'full_name', 'employee_code' => 'employee_code', 'joined_date' => 'joined_date', 'created_at' => 'created_at'],
            filterable: ['department_id' => 'department_id', 'position_id' => 'position_id', 'status' => 'status'],
            defaultSort: 'full_name',
        );
    }

    /**
     * Narrows the query by the filters it handles and returns the query string without them, for ListQuery.
     *
     * @param  Builder<*>  $query
     * @return array<array-key, mixed>
     */
    public function apply(Builder $query, Request $request): array
    {
        Validator::make($request->query(), [
            'filter.q' => ['string', 'max:'.self::MAX_QUERY],
            'filter.position_id' => ['uuid'],
            'filter.national_id' => ['string', 'max:50', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || NationalIdNormalizer::normalize($value) === null) {
                    $fail('The national id must have 9 or 12 digits.');
                }
            }],
        ])->validate();

        $input = $request->query();
        $filter = is_array($input['filter'] ?? null) ? $input['filter'] : [];

        if (is_string($filter['q'] ?? null) && $filter['q'] !== '') {
            $this->search($query, $filter['q']);
        }
        if (is_string($filter['national_id'] ?? null)) {
            $this->lookup($query, $request, $filter['national_id']);
        }

        unset($filter['q'], $filter['national_id']);
        if ($filter === []) {
            unset($input['filter']);
        } elseif (array_key_exists('filter', $input)) {
            $input['filter'] = $filter;
        }

        return $input;
    }

    /**
     * @param  Builder<*>  $query
     */
    private function search(Builder $query, string $text): void
    {
        // % and _ and the escape character of LIKE are plain characters in a search, not wildcards.
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $text).'%';

        $query->where(function (Builder $match) use ($like): void {
            $match->where('full_name', 'ilike', $like)
                ->orWhere('employee_code', 'ilike', $like)
                ->orWhere('email', 'ilike', $like);
        });
    }

    /**
     * @param  Builder<*>  $query
     */
    private function lookup(Builder $query, Request $request, string $nationalId): void
    {
        $caller = $request->user();
        if ($caller === null || ! $this->permissions->allows((string) $caller->getAuthIdentifier(), SensitiveGroup::PersonalData->viewPermission())) {
            throw new AuthorizationException;
        }

        $normalized = NationalIdNormalizer::normalize($nationalId) ?? '';
        $tenantId = $this->context->current() ?? '';

        $this->scope->apply($query, $request, SensitiveGroup::PersonalData->viewPermission(), ScopeColumns::employees());
        $query->whereIn('national_id_index', $this->index->candidates('employees.national_id', $tenantId, $normalized));
    }
}
