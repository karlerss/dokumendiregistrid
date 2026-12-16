<?php

use App\Http\Middleware\PortalAccessGate;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        apiPrefix: 'api',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Resolve admin sessions before the gate, but never bind a document or
        // run CSRF validation for a blocked public request.
        $middleware->web(prepend: [PortalAccessGate::class]);
        $middleware->appendToPriorityList(StartSession::class, PortalAccessGate::class);
        $middleware->throttleApi();
        $middleware->prependToGroup('api', [
            PortalAccessGate::class,
            \App\Http\Middleware\RequireUserAgent::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
