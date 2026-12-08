<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->append(\App\Http\Middleware\EnsureHttps::class);
        // Configuration is not loaded yet when this runs, so config() cannot be used here.
        // The trusted addresses are read per request from config/trustedproxy.php.
        $middleware->trustProxies(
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
            'enrollment.content.access' => \App\Http\Middleware\EnsureEnrollmentContentAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Records a signed-out attempt on an administrative route, then returns nothing so that the
        // normal 401 is rendered.
        $exceptions->render(function (\Illuminate\Auth\AuthenticationException $exception, \Illuminate\Http\Request $request) {
            \App\Support\AdminRefusals::onAdminRoute($request, null, \App\Support\AdminRefusals::UNAUTHENTICATED);
        });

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
