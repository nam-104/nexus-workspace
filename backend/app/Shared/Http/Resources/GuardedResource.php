<?php

namespace App\Shared\Http\Resources;

use App\Shared\Contracts\SensitiveDataAccess;
use Illuminate\Database\Eloquent\Model;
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
 *
 * It also notes, on the request, which guarded fields it kept for which record (takeDisclosed): whoever audits the
 * reads of confidential data takes the notes after the response is built, so the audit is made of what the response
 * really holds and cannot disagree with it. Only records that are models are noted (they have an id to name).
 */
abstract class GuardedResource extends JsonResource
{
    private const DISCLOSED = 'guarded_resource.disclosed';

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
     * The guarded fields that every record rendered during the request kept, by record id; empties the notes, so that
     * one request is audited once.
     *
     * @return array<string, list<string>>
     */
    final public static function takeDisclosed(Request $request): array
    {
        $disclosed = $request->attributes->get(self::DISCLOSED, []);
        $request->attributes->remove(self::DISCLOSED);

        return is_array($disclosed) ? $disclosed : [];
    }

    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        $data = $this->fields($request);
        $access = app(SensitiveDataAccess::class);
        $kept = [];

        foreach ($this->guardedFields() as $field => $permission) {
            if (! array_key_exists($field, $data)) {
                throw new LogicException(static::class." guards [{$field}], which it does not have.");
            }

            if ($access->allows($request, $permission, $this->resource)) {
                $kept[] = $field;
            } else {
                unset($data[$field]);
            }
        }

        if ($kept !== [] && $this->resource instanceof Model) {
            $disclosed = $request->attributes->get(self::DISCLOSED, []);
            $disclosed[(string) $this->resource->getKey()] = $kept;
            $request->attributes->set(self::DISCLOSED, $disclosed);
        }

        return $data;
    }
}
