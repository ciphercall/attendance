<?php

use App\Services\ZKTeco\ZktecoPruneProcess;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\TokenMismatchException;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

define('LARAVEL_START', microtime(true));

if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

require __DIR__.'/../vendor/autoload.php';

/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$kernel = $app->make(HttpKernel::class);
$kernel->bootstrap();

$request = Request::capture();
$app->instance('request', $request);

try {
    $response = (new Pipeline($app))
        ->send($request)
        ->through([
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            ValidateCsrfToken::class,
        ])
        ->then(function (Request $request) {
            return app(ZktecoPruneProcess::class)->handlePublicRequest($request);
        });
} catch (TokenMismatchException) {
    $response = redirect()->route('zkteco.dashboard')
        ->with('error', 'Session expired. Refresh and try again.');
} catch (HttpException $e) {
    $response = $e->getStatusCode() === 403
        ? response('This action is unauthorized.', 403)
        : redirect()->guest(route('login'));
} catch (Throwable $e) {
    report($e);
    $response = redirect()->route('zkteco.dashboard')
        ->with('error', 'Could not start daily prune.');
}

if (! $response instanceof Response) {
    $response = response((string) $response);
}

$response->send();
$kernel->terminate($request, $response);
