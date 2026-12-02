<?php

namespace App\Modules\Authorization\Presentation\Http\Requests;

use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Modules\Authorization\Domain\PermissionDefinition;
use App\Shared\Contracts\DataScope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ReplaceRolePermissionsRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            // Every grant the role should have; an empty list takes them all away.
            'permissions' => ['present', 'array', 'max:'.count(PermissionCatalog::all())],
            'permissions.*' => ['required', 'array:code,data_scope'],
            'permissions.*.code' => ['required', 'string', 'distinct', Rule::in(PermissionCatalog::codes())],
            'permissions.*.data_scope' => ['sometimes', 'string', Rule::in(array_map(fn (DataScope $s) => $s->value, DataScope::cases()))],
        ];
    }

    /**
     * A data permission needs its scope; an on/off permission takes none.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            foreach ((array) $this->input('permissions', []) as $i => $grant) {
                $definition = PermissionCatalog::find((string) ($grant['code'] ?? ''));
                $hasScope = array_key_exists('data_scope', (array) $grant);

                if ($definition?->scoped && ! $hasScope) {
                    $validator->errors()->add("permissions.{$i}.data_scope", 'This permission needs a data_scope ('.self::offered($definition).').');
                } elseif ($definition?->scoped && ! $definition->allows(DataScope::from((string) $grant['data_scope']))) {
                    $validator->errors()->add("permissions.{$i}.data_scope", 'This permission is not offered at that scope: use '.self::offered($definition).'.');
                } elseif ($definition !== null && ! $definition->scoped && $hasScope) {
                    $validator->errors()->add("permissions.{$i}.data_scope", 'This permission is on or off: it takes no data_scope.');
                }
            }
        }];
    }

    /** The scopes a permission offers, for a message: "OWN, TEAM, DEPARTMENT or TENANT". */
    private static function offered(PermissionDefinition $definition): string
    {
        $names = array_map(fn (DataScope $s) => $s->value, $definition->allowedScopes());
        $last = array_pop($names);

        return $names === [] ? (string) $last : implode(', ', $names).' or '.$last;
    }

    /**
     * The validated grants, permission code => scope (TENANT for an on/off permission).
     *
     * @return array<string, DataScope>
     */
    public function grants(): array
    {
        $grants = [];
        foreach ((array) $this->validated('permissions') as $grant) {
            $grant = (array) $grant;
            $grants[(string) $grant['code']] = DataScope::from((string) ($grant['data_scope'] ?? DataScope::Tenant->value));
        }

        return $grants;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'permissions' => ['description' => 'All the permissions the role should have; it replaces the current ones. An empty list takes them all away.', 'example' => [['code' => 'employee.view', 'data_scope' => 'DEPARTMENT'], ['code' => 'role.view']]],
            'permissions[].code' => ['description' => 'A permission code from the catalog.', 'example' => 'employee.view'],
            'permissions[].data_scope' => ['description' => 'For employee.* and department.* only, and required there: OWN, DEPARTMENT or TENANT (employee.* also offers TEAM).', 'example' => 'DEPARTMENT'],
        ];
    }
}
