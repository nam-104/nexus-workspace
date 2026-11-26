<?php

use App\Modules\Tenant\Presentation\Http\Middleware\RequirePlatformAdmin;
use App\Shared\Exceptions\ApiErrorRenderer;
use App\Shared\Http\Middleware\AssignRequestId;
use App\Shared\Http\Middleware\RequireHumanUser;
use App\Shared\Http\Middleware\RequirePermission;
use App\Shared\Http\Middleware\SecurityHeaders;
use App\Shared\Http\Middleware\ThrottleTokenGuessing;
use App\Shared\MultiTenancy\Middleware\IdentifyTenant;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Security headers on every response, errors and 404s included.
        $middleware->append(SecurityHeaders::class);
        // Cookie sessions (with CSRF protection) for the SPA, selected by the Origin of the request (config/sanctum.php).
        $middleware->statefulApi();
        // An API has no login page to send a guest to: without this, a request lacking "Accept: application/json" ends in 500.
        $middleware->redirectGuestsTo(fn () => null);
        // The request id must exist before authentication can fail, so it runs first.
        $middleware->appendToGroup('api', AssignRequestId::class);
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: AssignRequestId::class);
        // Refused Bearer tokens are counted per address, so guessing a token is slowed down before authentication runs.
        $middleware->appendToGroup('api', ThrottleTokenGuessing::class);
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: ThrottleTokenGuessing::class);
        $middleware->alias([
            'tenant' => IdentifyTenant::class,
            'human' => RequireHumanUser::class,
            // /admin/*: platform administrators only, anyone else gets 404 (P1-12).
            'platform.admin' => RequirePlatformAdmin::class,
            // RBAC (P1-10): permission:<code> from the permission catalog, checked inside the tenant context.
            'permission' => RequirePermission::class,
            // Sanctum: the token must carry all (abilities) or any (ability) of the listed abilities.
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
        ]);
        // Route model binding queries tenant-bound models, so the tenant context must exist before it runs.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: IdentifyTenant::class);
        // Permissions are those of the request's tenant, so they are checked once its context exists.
        $middleware->appendToPriorityList(after: IdentifyTenant::class, append: RequirePermission::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => true);
        $exceptions->render(new ApiErrorRenderer);
    })->create();
