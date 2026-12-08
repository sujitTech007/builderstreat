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
        $middleware->alias([
            'subscribed' => \App\Http\Middleware\EnsureActiveSubscription::class,
            'admin' => \App\Http\Middleware\AdminMiddleware::class,
            'seller' => \App\Http\Middleware\SellerMiddleware::class,
            'buyer' => \App\Http\Middleware\BuyerMiddleware::class,
            'api.auth' => \App\Http\Middleware\ApiAuthenticate::class,
            'api.role' => \App\Http\Middleware\ApiAuthorizeRole::class,
            'api.subscribed' => \App\Http\Middleware\ApiRequireActiveSubscription::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn ($request, $exception) => $request->is('api/*') || $request->is('api')
        );

        $exceptions->render(function (\Illuminate\Validation\ValidationException $exception, \Illuminate\Http\Request $request) {
            if ($request->is('api/*') || $request->is('api')) {
                return response()->json([
                    'status' => false,
                    'message' => 'Validation failed.',
                    'errors' => $exception->errors(),
                ], 422);
            }
        });

        $exceptions->render(function (\Illuminate\Auth\AuthenticationException $exception, \Illuminate\Http\Request $request) {
            if ($request->is('api/*') || $request->is('api')) {
                return response()->json([
                    'status' => false,
                    'message' => 'Authentication is required.',
                    'errors' => (object) [],
                ], 401);
            }
        });

        $exceptions->render(function (\Illuminate\Auth\Access\AuthorizationException $exception, \Illuminate\Http\Request $request) {
            if ($request->is('api/*') || $request->is('api')) {
                return response()->json([
                    'status' => false,
                    'message' => $exception->getMessage() ?: 'You are not authorized to perform this action.',
                    'errors' => (object) [],
                ], 403);
            }
        });

        $exceptions->render(function (\Illuminate\Database\Eloquent\ModelNotFoundException $exception, \Illuminate\Http\Request $request) {
            if ($request->is('api/*') || $request->is('api')) {
                return response()->json([
                    'status' => false,
                    'message' => 'The requested resource was not found.',
                    'errors' => (object) [],
                ], 404);
            }
        });

        $exceptions->render(function (\Illuminate\Database\QueryException $exception, \Illuminate\Http\Request $request) {
            if ($request->is('api/*') || $request->is('api')) {
                report($exception);

                return response()->json([
                    'status' => false,
                    'message' => 'A database error occurred while processing the request.',
                    'errors' => (object) [],
                ], 500);
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception, \Illuminate\Http\Request $request) {
            if ($request->is('api/*') || $request->is('api')) {
                $status = $exception->getStatusCode();
                $message = $exception->getMessage();

                return response()->json([
                    'status' => false,
                    'message' => $message !== '' ? $message : ($status === 404 ? 'The requested resource was not found.' : 'The request could not be completed.'),
                    'errors' => (object) [],
                ], $status);
            }
        });

        $exceptions->render(function (\Throwable $exception, \Illuminate\Http\Request $request) {
            if ($request->is('api/*') || $request->is('api')) {
                report($exception);

                return response()->json([
                    'status' => false,
                    'message' => 'An unexpected server error occurred.',
                    'errors' => (object) [],
                ], 500);
            }
        });
    })->create();
