<?php

namespace App\Shared\Http\Resources;

use App\Shared\Contracts\SensitiveDataAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;

/**
 * An API Resource with sensitive fields (docs/security/security-policy.md, mục 3): each one names the permission that
 * guards it, and a caller who may not see it gets a response without that field at all (not null, not empty).
 *
 * toArray() is final, so every path that renders a resource (single, collection, ListResponse) drops the fields; a
 * resource writes its fields in fields() instead. The architecture test makes any resource with a field that looks
 * sensitive extend this class and declare the field.
 */
abstract class GuardedResource extends JsonResource
{
    /**
     * @return array<string, string> field => permission that guards it, e.g. ['salary' => 'employee.salary.view']
     */
    abstract protected function guardedFields(): array;

    /**
     * Every field of the resource, sensitive ones included.
     *
     * @return array<string, mixed>
     */
    abstract protected function fields(Request $request): array;

    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        $data = $this->fields($request);
        $access = app(SensitiveDataAccess::class);

        foreach ($this->guardedFields() as $field => $permission) {
            if (! array_key_exists($field, $data)) {
                throw new LogicException(static::class." guards [{$field}], which it does not have.");
            }

            if (! $access->allows($request, $permission, $this->resource)) {
                unset($data[$field]);
            }
        }

        return $data;
    }
}
