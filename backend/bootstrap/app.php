<?php

use App\Shared\Exceptions\ApiErrorRenderer;
use App\Shared\Http\Middleware\AssignRequestId;
use App\Shared\MultiTenancy\Middleware\IdentifyTenant;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The request id must exist before authentication can fail, so it runs first.
        $middleware->appendToGroup('api', AssignRequestId::class);
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: AssignRequestId::class);
        $middleware->alias(['tenant' => IdentifyTenant::class]);
        // Route model binding queries tenant-bound models, so the tenant context must exist before it runs.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: IdentifyTenant::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => true);
        $exceptions->render(new ApiErrorRenderer);
    })->create();
