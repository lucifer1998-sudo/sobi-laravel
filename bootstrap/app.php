<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )

    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->alias(['role.any' => \App\Http\Middleware\EnsureUserHasRole::class]);
        // There is no login page here; signing in happens on the website. A
        // signed-out visitor who lands on a web route goes there.
        $middleware->redirectGuestsTo(fn () => rtrim((string) config('services.frontend.url'), '/') ?: '/');

        // The web group matters too: login, logout, register and the email
        // verification routes sit outside /api and still return copy people read.
        $middleware->api(prepend: [\App\Http\Middleware\SetLocale::class]);
        $middleware->web(prepend: [\App\Http\Middleware\SetLocale::class]);
        // $middleware->validateCsrfTokens(except: [
        //     '/login',
        //     '/register',
        // ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The API always answers in JSON, even when a browser opens a URL
        // directly (a PDF link, say): signed out is a 401, not a redirect.
        $exceptions->shouldRenderJsonWhen(fn (\Illuminate\Http\Request $request) => $request->is('api/*') || $request->expectsJson());
    })->create();
