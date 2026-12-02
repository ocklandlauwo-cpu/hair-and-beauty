<?php

use App\Http\Middleware\EnsureBusinessAccess;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\PreventDuplicateSubmission;
use App\Http\Middleware\RequireFeature;
use App\Http\Middleware\RequireModule;
use App\Http\Middleware\RequirePermission;
use App\Http\Middleware\SetDbSessionContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend(HandleCors::class);
        $middleware->prependToGroup('api', SetDbSessionContext::class);
        $middleware->alias(['no-dups' => PreventDuplicateSubmission::class, 'super-admin' => EnsureSuperAdmin::class, 'business-access' => EnsureBusinessAccess::class, 'feature' => RequireFeature::class, 'module' => RequireModule::class, 'permission' => RequirePermission::class]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(
            fn ($request) => $request->expectsJson() || $request->is('api/*')
        );
    })->create();
