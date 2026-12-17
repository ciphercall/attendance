<?php

use App\Models\MobileAppEndpointConfig;
use App\Services\AccessControlService;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\TokenMismatchException;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

if (! function_exists('zkteco_ks_log')) {
    function zkteco_ks_log(Throwable $e): void
    {
        $line = date('c').' '.$e::class.': '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine()."\n";
        $path = dirname(__DIR__).'/storage/logs/zkteco-ks.log';
        $dir = dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($path, $line, FILE_APPEND);
    }
}

if (! function_exists('zkteco_ks_plain_error')) {
    function zkteco_ks_plain_error(Throwable $e): void
    {
        zkteco_ks_log($e);
        if (! headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=UTF-8');
            header('Cache-Control: no-store');
        }
        $detail = $e::class.': '.$e->getMessage();

        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>ZKTeco Maps key</title></head><body>';
        echo '<h1>Google Maps API key</h1>';
        echo '<p>Could not boot the Maps key page.</p>';
        echo '<p><code>'.htmlspecialchars($detail, ENT_QUOTES, 'UTF-8').'</code></p>';
        echo '<p><a href="/login">Open login</a> · <a href="/reports/geo-tracking">Open Geo Tracking</a></p>';
        echo '</body></html>';
    }
}

if (! function_exists('zkteco_ks_handle')) {
    function zkteco_ks_handle(Request $request): Response
    {
        $user = $request->user() ?? (function_exists('auth') ? auth()->user() : null);
        if ($user === null) {
            return redirect('/login');
        }

        $allowed = false;
        try {
            $allowed = app(AccessControlService::class)->userCan($user, 'settings.mobile_app.edit');
        } catch (Throwable) {
            $allowed = (bool) ($user->is_super_admin ?? false);
        }
        if (! $allowed) {
            return response('This action is unauthorized.', 403);
        }

        if (! app()->runningUnitTests() && function_exists('opcache_reset')) {
            opcache_reset();
        }

        if ($request->isMethod('POST')) {
            $key = trim((string) $request->input('maps_key', ''));
            if ($key === '') {
                return redirect('/zkteco-ks.php')
                    ->with('error', 'Paste a Google Maps API key first.');
            }
            if (strlen($key) > 500) {
                return redirect('/zkteco-ks.php')
                    ->with('error', 'That value is too long to be a Maps API key.');
            }

            MobileAppEndpointConfig::query()->updateOrCreate(
                ['key' => 'web.google.maps_key'],
                [
                    'category' => 'web',
                    'label' => 'Google Maps API key',
                    'path_or_value' => $key,
                    'enabled' => true,
                    'sort_order' => 90,
                ],
            );

            return redirect('/zkteco-ks.php')
                ->with('status', 'Google Maps key saved. Open Geo Tracking to load the map.');
        }

        return response(zkteco_ks_html(), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}

if (! function_exists('zkteco_ks_configured')) {
    function zkteco_ks_configured(): bool
    {
        $fromEnv = trim((string) config('services.google.maps_key'));
        if ($fromEnv !== '') {
            return true;
        }

        return trim((string) MobileAppEndpointConfig::query()
            ->where('key', 'web.google.maps_key')
            ->value('path_or_value')) !== '';
    }
}

if (! function_exists('zkteco_ks_html')) {
    function zkteco_ks_html(): string
    {
        $csrf = htmlspecialchars((string) csrf_token(), ENT_QUOTES, 'UTF-8');
        $status = session('status');
        $error = session('error');
        $configured = zkteco_ks_configured();
        $statusHtml = is_string($status) && $status !== ''
            ? '<p class="ok">'.htmlspecialchars($status, ENT_QUOTES, 'UTF-8').'</p>'
            : '';
        $errorHtml = is_string($error) && $error !== ''
            ? '<p class="err">'.htmlspecialchars($error, ENT_QUOTES, 'UTF-8').'</p>'
            : '';
        $state = $configured
            ? '<p>A Maps key is already saved. Paste a new key only if you need to replace it.</p>'
            : '<p>No Maps key is saved yet. GitHub apply does not copy <code>.env</code>.</p>';

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ZKTeco Maps key</title>
    <style>
        body { font-family: system-ui, sans-serif; max-width: 40rem; margin: 2rem auto; padding: 0 1rem; color: #0f172a; }
        label { display: block; font-weight: 600; margin-bottom: 0.35rem; }
        input[type="password"] { width: 100%; box-sizing: border-box; padding: 0.55rem 0.7rem; font-family: ui-monospace, monospace; }
        button { margin-top: 0.85rem; padding: 0.5rem 0.9rem; }
        .ok { color: #047857; }
        .err { color: #be123c; }
        a { color: #0369a1; }
    </style>
</head>
<body>
    <h1>Google Maps API key</h1>
    {$state}
    {$statusHtml}
    {$errorHtml}
    <form method="post" action="/zkteco-ks.php" autocomplete="off">
        <input type="hidden" name="_token" value="{$csrf}">
        <label for="maps_key">Google Maps API key</label>
        <input id="maps_key" name="maps_key" type="password" autocomplete="new-password" required>
        <button type="submit">Save key</button>
    </form>
    <p><a href="/reports/geo-tracking">Open Geo Tracking</a></p>
</body>
</html>
HTML;
    }
}

$standalone = ! defined('ZKTECO_KS_VIA_LARAVEL');

if ($standalone) {
    if (! defined('LARAVEL_START')) {
        define('LARAVEL_START', microtime(true));
    }

    $kernel = null;
    $request = null;

    try {
        if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
            require $maintenance;
        }

        require __DIR__.'/../vendor/autoload.php';

        spl_autoload_register(static function (string $class): void {
            if (! str_starts_with($class, 'App\\')) {
                return;
            }
            $relative = str_replace('\\', '/', substr($class, 4));
            $path = dirname(__DIR__).'/app/'.$relative.'.php';
            if (is_file($path)) {
                require $path;
            }
        }, true, true);

        $loaded = require_once __DIR__.'/../bootstrap/app.php';
        $app = $loaded instanceof Application
            ? $loaded
            : (function_exists('app') ? app() : null);
        if (! $app instanceof Application) {
            throw new RuntimeException('Laravel application failed to boot.');
        }

        TrustProxies::at('*');

        $request = Request::capture();
        $app->instance('request', $request);
        $app->instance(Request::class, $request);

        $kernel = $app->make(HttpKernel::class);
        $kernel->bootstrap();
    } catch (Throwable $e) {
        zkteco_ks_plain_error($e);
        exit(1);
    }

    try {
        $response = (new Pipeline($app))
            ->send($request)
            ->through([
                TrustProxies::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                ValidateCsrfToken::class,
            ])
            ->then(function (Request $request) {
                return zkteco_ks_handle($request);
            });
    } catch (TokenMismatchException) {
        $response = redirect('/zkteco-ks.php');
    } catch (HttpException $e) {
        $response = $e->getStatusCode() === 403
            ? response('This action is unauthorized.', 403)
            : redirect('/login');
    } catch (Throwable $e) {
        zkteco_ks_log($e);
        $response = redirect('/login');
    }

    if (! $response instanceof Response) {
        $response = response((string) $response);
    }

    $response->send();
    if ($kernel !== null && $request instanceof Request) {
        $kernel->terminate($request, $response);
    }

    return $response;
}

return zkteco_ks_handle(request());
