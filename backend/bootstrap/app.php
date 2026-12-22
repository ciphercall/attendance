<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware('api')
                ->group(base_path('routes/iclock.php'));

            Route::middleware('api')
                ->group(base_path('routes/hikvision.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Cloudflare / reverse proxies terminate TLS; trust X-Forwarded-* so
        // redirects and Livewire URLs stay https (avoids Secure-cookie login bounce).
        $middleware->trustProxies(at: '*');

        $middleware->alias([
            'jwt.auth' => \Tymon\JWTAuth\Http\Middleware\Authenticate::class,
            'permission' => \App\Http\Middleware\EnsurePermission::class,
        ]);

        // After GitHub apply, footer SHA updates on disk but php-fpm keeps old bytecode.
        $middleware->appendToGroup('web', \App\Http\Middleware\ResetOpcacheOnDeploySha::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\ResetOpcacheOnDeploySha::class);

        $middleware->validateCsrfTokens(except: [
            'iclock/*',
            'iot/*',
            'hikvision/*',
            'livewire/*',
            'livewire-*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Device endpoints were registered outside `api/*`, so any exception
        // there rendered an HTML page the terminal cannot parse (it then retried
        // the same payload forever). Render protocol-shaped errors instead.
        // `pcns/*` is the browser's JSON notification API: a redirect or an HTML
        // error page there would break the bell/inbox fetch calls.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->is('hikvision/*') || $request->is('pcns/*'),
        );

        $exceptions->render(function (\Throwable $e, Request $request) {
            if ($request->is('iclock/*')) {
                report($e);

                // ZKTeco ADMS push protocol: a plain "ERROR" tells the device
                // to re-send. Never return HTML or a stack trace to a terminal.
                return response('ERROR', 500)
                    ->header('Content-Type', 'text/plain')
                    ->header('Retry-After', '60');
            }

            if ($request->is('hikvision/*')) {
                report($e);

                return response()->json([
                    'status' => 500,
                    'code' => '0x0020000e',
                    'errorMsg' => 'Internal server error.',
                ], 500);
            }

            // API JSON uses the canonical envelope, same shape as the rest of the
            // workspace backends.
            if ($request->is('api/*') || $request->expectsJson()) {
                return \App\Support\ApiError::handle($e, $request);
            }

            return null;
        });
    })->create();
