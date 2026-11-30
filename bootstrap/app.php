<?php

use App\Http\Middleware\AuthenticateApiClient;
use App\Http\Middleware\AuthenticateResoClient;
use App\Http\Middleware\ProtectResoEndpoints;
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
    ->withMiddleware(function (Middleware $middleware): void {

        /*
         * Global RESO endpoint protection.
         */
        $middleware->prepend(
            ProtectResoEndpoints::class
        );

        $middleware->append(
            \App\Http\Middleware\InlineLivewirePreview::class
        );

        /*
         * TPX and RESO API authentication.
         *
         * Existing TPX API: tpx.api
         * RESO OAuth API: reso.api
         */
        $middleware->alias([
            'tpx.api' => AuthenticateApiClient::class,
            'reso.api' => AuthenticateResoClient::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();