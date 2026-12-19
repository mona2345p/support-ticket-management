<?php

use App\Exceptions\AuthorizationDenialException;
use App\Exceptions\TicketConcurrencyException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->renderable(function (
            TicketConcurrencyException|AuthorizationDenialException $exception,
            Request $request,
        ) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            return response()->json(
                ['message' => $exception->getMessage()],
                $exception->getStatusCode(),
                [],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            );
        });
    })->create();
