<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(\App\Http\Middleware\SecurityHeaders::class);

        $middleware->api(prepend: [
            \Illuminate\Http\Middleware\HandleCors::class,
        ]);

        $middleware->throttleApi('300,1');

        $middleware->redirectGuestsTo(fn () => null);

        $middleware->alias([
            'permission' => \App\Http\Middleware\CheckPermission::class,
            'verified_member' => \App\Http\Middleware\RequireVerifiedEmail::class,
            'coach' => \App\Http\Middleware\RequireCoachRole::class,
            'members_export' => \App\Http\Middleware\RequireMembersExport::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Report unhandled exceptions to Sentry. No-ops when SENTRY_LARAVEL_DSN
        // is empty (local dev), so this only fires on staging/prod where the DSN
        // is set in Coolify env. Respects Laravel's dont-report list.
        \Sentry\Laravel\Integration::handles($exceptions);

        $exceptions->shouldRenderJsonWhen(fn () => true);

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            return response()->json([
                'message' => 'Route not found',
                'status' => 404,
            ], 404);
        });

        $exceptions->render(function (ValidationException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            return response()->json([
                'message' => 'Unauthenticated.',
                'status' => 401,
            ], 401);
        });

        $exceptions->render(function (\Throwable $e, Request $request) {
            if ($e instanceof HttpExceptionInterface) {
                $status = $e->getStatusCode();
                $message = $e->getMessage() ?: 'Error';

                return response()->json([
                    'message' => $message,
                    'status' => $status,
                ], $status);
            }

            if (app()->hasDebugModeEnabled()) {
                return null; // Let Laravel render the debug response
            }

            return response()->json([
                'message' => 'Server error',
                'status' => 500,
            ], 500);
        });
    })->create();
