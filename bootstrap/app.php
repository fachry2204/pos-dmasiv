<?php

use App\Console\Commands\CreateAdminUser;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([CreateAdminUser::class])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        // Behind a reverse proxy (Plesk/nginx) set TRUSTED_PROXIES=* or a comma-separated IP list in .env
        // so the real client IP is used (login throttling, audit log) and HTTPS is detected.
        $proxies = trim((string) env('TRUSTED_PROXIES', ''));
        if ($proxies !== '') {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Friendly Indonesian JSON errors for the API; validation errors keep Laravel's default shape.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! ($request->is('api/*') || $request->expectsJson()) || $e instanceof ValidationException) {
                return null;
            }
            $json = fn (string $message, int $status, array $headers = []) => response()->json(['message' => $message], $status, $headers);
            if ($e instanceof AuthenticationException) {
                return $json('Sesi berakhir. Silakan masuk kembali.', 401);
            }
            if ($e instanceof AuthorizationException || ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 403)) {
                return $json('Anda tidak memiliki akses untuk tindakan ini.', 403);
            }
            if ($e instanceof ModelNotFoundException || $e instanceof NotFoundHttpException) {
                return $json('Data tidak ditemukan.', 404);
            }
            if ($e instanceof MethodNotAllowedHttpException) {
                return $json('Metode tidak diizinkan.', 405);
            }
            if ($e instanceof ThrottleRequestsException) {
                $headers = $e->getHeaders();
                $wait = (int) ($headers['Retry-After'] ?? 60);
                return $json("Terlalu banyak percobaan. Coba lagi dalam {$wait} detik.", 429, $headers);
            }
            if (! config('app.debug') && ! ($e instanceof HttpExceptionInterface && $e->getStatusCode() < 500)) {
                return $json('Terjadi kesalahan pada server. Coba lagi atau hubungi admin.', 500);
            }

            return null;
        });
    })->create();
