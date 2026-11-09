<?php

namespace App\Shared\Contracts;

use Illuminate\Http\Request;

/**
 * Whether the caller of a request may see the sensitive data (salary, contract, personal data) that a permission
 * guards on one record. Implemented by the Authorization module; read by GuardedResource.
 *
 * Fails closed: no person (anonymous or an integration token), no tenant context or no permission means no.
 * A permission code that is not in the permission catalog is a programming error and throws.
 */
interface SensitiveDataAccess
{
    public function allows(Request $request, string $permission, mixed $record): bool;
}
