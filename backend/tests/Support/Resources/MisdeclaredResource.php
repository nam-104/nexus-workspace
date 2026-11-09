<?php

namespace Tests\Support\Resources;

use App\Shared\Http\Resources\GuardedResource;
use Illuminate\Http\Request;

/**
 * A resource with a mistake in its declaration, given as [field => permission] guards and the fields it has.
 *
 * @property array{guards: array<string, string>, fields: array<string, mixed>} $resource
 */
final class MisdeclaredResource extends GuardedResource
{
    protected function guardedFields(): array
    {
        return $this->resource['guards'];
    }

    protected function fields(Request $request): array
    {
        return $this->resource['fields'];
    }
}
