<?php

// bootstrap/app.php of a Laravel 11 or 12 app, with the one line this example adds (validateCsrfTokens).

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->validateCsrfTokens(except: ['zuvosign/webhooks']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
