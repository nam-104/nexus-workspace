<?php

namespace App\Shared\Http\Middleware;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For routes that belong to a person (their profile, their workspaces, their devices): an integration token, whose
 * caller is a workspace and not a person, is refused with 403. Must run after authentication.
 */
class RequireHumanUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $caller = $request->user();

        if ($caller === null) {
            throw new AuthenticationException;
        }

        if (! self::isPerson($caller)) {
            throw new AuthorizationException('This route is only for people, not for integration tokens.');
        }

        return $next($request);
    }

    /**
     * Whether the caller of a request is a person. An integration token's caller is a workspace (a model that is not
     * Authenticatable), so this tells the two apart without naming either module's classes.
     */
    public static function isPerson(object $caller): bool
    {
        return $caller instanceof Authenticatable;
    }

    /** The user who sent the request; null for an integration token, which acts for a workspace, and for nobody. */
    public static function personId(Request $request): ?string
    {
        $caller = $request->user();

        return $caller !== null && self::isPerson($caller) ? (string) $caller->getAuthIdentifier() : null;
    }
}
