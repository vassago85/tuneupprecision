<?php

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
        // Behind the reverse proxy (Nginx Proxy Manager) that terminates SSL,
        // trust the forwarded headers so the app detects HTTPS correctly
        // (needed for secure cookies, absolute URLs and Filament login).
        $middleware->trustProxies(at: '*');

        // Paystack signs its webhook with HMAC-SHA512 on the raw body —
        // signature verification in PaystackWebhookController is what
        // authenticates the request, not CSRF. Paystack never sees our
        // cookie, so it can't present a CSRF token.
        $middleware->validateCsrfTokens(except: [
            'pay/paystack/webhook',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
