<?php

declare(strict_types=1);

use App\Exceptions\Voucher\VoucherException;
use App\Http\Middleware\AuthenticateShop;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TrustProxiesFromConfig;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['auth.shop' => AuthenticateShop::class]);

        // Per-shop throttle musí bežať až po autentifikácii – poradie je zafixované, nie náhodné.
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: AuthenticateShop::class);

        $middleware->web(append: [SecurityHeaders::class]);

        // Proxies sa čítajú z configu až pri requeste (env() by po `config:cache` vrátil null).
        $middleware->replace(TrustProxies::class, TrustProxiesFromConfig::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $isApi = fn (Request $request): bool => $request->is('api/*');

        // Doménové chyby sú očakávané odpovede pre pokladňu, nie chyby aplikácie – nelogovať.
        $exceptions->dontReport(VoucherException::class);

        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $isApi($request) || $request->expectsJson());

        // Jednotný tvar chýb API: { error_code, message }.
        $exceptions->render(fn (VoucherException $e) => response()->json([
            'error_code' => $e->errorCode(),
            'message' => $e->getMessage(),
        ], $e->status()));

        $exceptions->render(function (ValidationException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json([
                    'error_code' => 'validation_failed',
                    'message' => $e->getMessage(),
                    'errors' => $e->errors(),
                ], 422);
            }
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return response()->json([
                    'error_code' => 'too_many_requests',
                    'message' => 'Too many requests.',
                ], 429, $e->getHeaders());
            }
        });

        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                $status = $e->getStatusCode();

                // Pevná správa podľa statusu – getMessage() môže obsahovať interné názvy tried/routes.
                return response()->json([
                    'error_code' => $status === 404 ? 'not_found' : 'http_error',
                    'message' => Response::$statusTexts[$status] ?? 'HTTP error.',
                ], $status, $e->getHeaders());
            }
        });

        // Posledná poistka: aj neočakávaná chyba má v API rovnaký tvar a v produkcii neprezradí detaily.
        $exceptions->render(function (Throwable $e, Request $request) use ($isApi) {
            $handledByFramework = $e instanceof ModelNotFoundException
                || $e instanceof AuthenticationException
                || $e instanceof AuthorizationException;

            if ($isApi($request) && ! $handledByFramework && ! config('app.debug')) {
                return response()->json([
                    'error_code' => 'server_error',
                    'message' => 'Internal server error.',
                ], 500);
            }
        });
    })->create();
