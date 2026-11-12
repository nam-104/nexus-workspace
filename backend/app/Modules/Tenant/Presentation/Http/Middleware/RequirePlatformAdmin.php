<?php

namespace App\Modules\Tenant\Presentation\Http\Middleware;

use App\Modules\Tenant\Infrastructure\Admin\PlatformAdmins;
use App\Shared\Http\Middleware\RequireHumanUser;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Lets only a platform administrator through. Everyone else, an integration token included, gets 404, not 403: a
 * person who is not an administrator learns nothing about /admin, not even that it exists.
 */
class RequirePlatformAdmin
{
    public function __construct(private readonly PlatformAdmins $admins) {}

    public function handle(Request $request, Closure $next): Response
    {
        $caller = $request->user();

        if ($caller === null) {
            throw new AuthenticationException;
        }

        if (! RequireHumanUser::isPerson($caller) || ! $this->admins->isAdmin((string) $caller->getAuthIdentifier())) {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }
}
