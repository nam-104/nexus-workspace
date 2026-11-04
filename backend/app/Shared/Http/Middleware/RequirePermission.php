<?php

namespace App\Shared\Http\Middleware;

use App\Shared\Contracts\PermissionChecker;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * permission:<code>: the person calling must hold that permission in the tenant of the request. Runs after
 * authentication and after the tenant middleware (it checks inside the tenant context). Repeat it for several
 * permissions; each must be held.
 *
 * Integration tokens are refused (403): they are not people and are limited by their abilities instead.
 */
class RequirePermission
{
    public function __construct(private readonly PermissionChecker $permissions) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $caller = $request->user();

        if ($caller === null) {
            throw new AuthenticationException;
        }

        if (! RequireHumanUser::isPerson($caller)) {
            throw new AuthorizationException('Integration tokens are limited by their abilities, not by roles.');
        }

        if (! $this->permissions->allows((string) $caller->getAuthIdentifier(), $permission)) {
            throw new AuthorizationException;
        }

        return $next($request);
    }
}
