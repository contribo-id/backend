<?php

use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureOnboarded;
use App\Http\Middleware\EnsureProjectActive;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api/v1',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        $middleware->statefulApi();
        $middleware->throttleApi('api');
        $middleware->alias([
            'account.active' => EnsureAccountActive::class,
            'admin' => EnsureAdmin::class,
            'onboarded' => EnsureOnboarded::class,
            'project.active' => EnsureProjectActive::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Menambahkan "code" yang stabil ke semua error JSON agar frontend tidak mencocokkan teks.
        $exceptions->respond(function (Response $response) {
            if (! $response instanceof JsonResponse || $response->getStatusCode() < 400) {
                return $response;
            }

            $data = (array) $response->getData(true);
            $data['code'] ??= match ($response->getStatusCode()) {
                401 => 'unauthenticated',
                403 => 'forbidden',
                404 => 'not_found',
                419 => 'csrf_mismatch',
                422 => 'validation_failed',
                429 => 'rate_limited',
                default => 'error',
            };

            return $response->setData($data);
        });
    })->create();
