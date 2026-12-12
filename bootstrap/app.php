<?php

use App\Http\Middleware\EnsureActiveStaff;
use App\Http\Middleware\EnsurePermission;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Channel login for live updates: POST /api/broadcasting/auth with the Sanctum session cookie.
    ->withBroadcasting(__DIR__.'/../routes/channels.php', [
        'prefix' => 'api',
        'middleware' => ['api', 'auth:sanctum', 'active.staff'],
    ])
    ->withMiddleware(function (Middleware $middleware) {
        // Requests from the POS frontend use the session cookie (Sanctum SPA login).
        $middleware->statefulApi();

        $middleware->alias([
            'permission' => EnsurePermission::class,
            'active.staff' => EnsureActiveStaff::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // The API always answers with JSON, never an HTML page or a redirect.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
    })->create();
