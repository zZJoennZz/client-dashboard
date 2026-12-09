<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->validateCsrfTokens(except: [
            'stripe/webhook',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (TokenMismatchException $exception, Request $request) {
            if ($request->expectsJson() || $request->ajax() || $request->is('api/*') || $request->is('dashboard/*')) {
                return response()->json([
                    'message' => 'Your session expired or could not be verified. Refresh the page, then try the payment again. No payment details were lost.',
                    'error_code' => 'csrf_session_expired',
                ], 419);
            }

            return response()->view('errors.419', [
                'message' => 'Your session expired. Please refresh and try again.',
            ], 419);
        });
    })->create();
