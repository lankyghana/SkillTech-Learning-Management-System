<?php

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
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->append(\App\Http\Middleware\EnsureHttps::class);
        $middleware->trustProxies(
            at: config('security.trusted_proxies') ?: null,
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
                | Request::HEADER_X_FORWARDED_AWS_ELB
        );

        // IMPORTANT: API routes must be stateless.
        // Do not include session/CSRF middleware here, otherwise POST requests
        // (e.g. /api/login, /api/register) will fail with 419 CSRF token errors.
        $middleware->api(append: [
            \App\Http\Middleware\HandleCors::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            'throttle:api',
        ]);

        $middleware->web(append: [
            //
        ]);

        $middleware->alias([
            'active.enrollment' => \App\Http\Middleware\EnsureActiveEnrollment::class,
            'role' => \App\Http\Middleware\RoleMiddleware::class,
            'permission' => \App\Http\Middleware\PermissionMiddleware::class,
            'course.started' => \App\Http\Middleware\EnsureCourseHasStarted::class,
            'session.course.started' => \App\Http\Middleware\EnsureSessionCourseHasStarted::class,
            'course.balance' => \App\Http\Middleware\EnsureEnrollmentBalanceCleared::class,
            'session.course.balance' => \App\Http\Middleware\EnsureSessionEnrollmentBalanceCleared::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (\Illuminate\Auth\Access\AuthorizationException $exception, \Illuminate\Http\Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'code' => 'FORBIDDEN',
                    'message' => 'Forbidden.',
                ], 403);
            }
        });

        $exceptions->render(function (\Illuminate\Database\Eloquent\ModelNotFoundException $exception, \Illuminate\Http\Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'code' => 'NOT_FOUND',
                    'message' => 'Resource not found.',
                ], 404);
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException $exception, \Illuminate\Http\Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'code' => 'FORBIDDEN',
                    'message' => 'Forbidden.',
                ], 403);
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $exception, \Illuminate\Http\Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'code' => 'NOT_FOUND',
                    'message' => 'Resource not found.',
                ], 404);
            }
        });
    })->create();
