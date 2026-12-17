<?php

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
use Illuminate\Support\Facades\DB;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

if (! function_exists('zkteco_vd_log')) {
    function zkteco_vd_log(Throwable $e): void
    {
        $line = date('c').' '.$e::class.': '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine()."\n";
        $path = dirname(__DIR__).'/storage/logs/zkteco-vd.log';
        $dir = dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($path, $line, FILE_APPEND);
    }
}

if (! function_exists('zkteco_vd_plain_error')) {
    function zkteco_vd_plain_error(Throwable $e): void
    {
        zkteco_vd_log($e);
        if (! headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=UTF-8');
            header('Cache-Control: no-store');
        }
        $detail = $e::class.': '.$e->getMessage();

        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>ZKTeco reclaim</title></head><body>';
        echo '<h1>ZKTeco disk reclaim</h1>';
        echo '<p>Could not boot the reclaim page.</p>';
        echo '<p><code>'.htmlspecialchars($detail, ENT_QUOTES, 'UTF-8').'</code></p>';
        echo '<p><a href="/login">Open login</a> · <a href="/zkteco/dashboard">Open dashboard</a></p>';
        echo '</body></html>';
    }
}

if (! function_exists('zkteco_vd_handle')) {
    function zkteco_vd_handle(Request $request): Response
    {
        $user = $request->user() ?? (function_exists('auth') ? auth()->user() : null);
        if ($user === null) {
            return redirect('/login');
        }

        $allowed = false;
        try {
            $allowed = app(AccessControlService::class)->userCan($user, 'zkteco.dashboard.maintenance');
        } catch (Throwable) {
            $allowed = (bool) ($user->is_super_admin ?? false) || (bool) ($user->is_admin ?? false);
        }
        if (! $allowed) {
            return response('This action is unauthorized.', 403);
        }

        $opcacheReset = false;
        if (! app()->runningUnitTests() && function_exists('opcache_reset')) {
            $opcacheReset = (bool) opcache_reset();
        }

        if ($request->isMethod('POST')) {
            if (! $request->boolean('reclaim_acknowledged')) {
                return redirect('/zkteco-vd.php')
                    ->with('error', 'Confirm the quiet-hours checklist first.');
            }

            if (! zkteco_vd_spawn()) {
                return redirect('/zkteco-vd.php')
                    ->with('error', 'Could not start disk reclaim.');
            }

            return redirect('/zkteco-vd.php')
                ->with('status', 'VACUUM FULL started in a new CLI process. Stay on this page. The site may 502 until the exclusive lock is released. Then hard-refresh the dashboard.');
        }

        $payload = zkteco_vd_payload($opcacheReset);
        if ($request->query('format') === 'json' || $request->expectsJson()) {
            return response()->json($payload);
        }

        return response(zkteco_vd_html($payload), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}

if (! function_exists('zkteco_vd_payload')) {
    /**
     * @return array<string, mixed>
     */
    function zkteco_vd_payload(bool $opcacheReset): array
    {
        $bytes = 0;
        try {
            if (DB::connection()->getDriverName() === 'pgsql') {
                $bytes = (int) (DB::selectOne("SELECT pg_total_relation_size('zkteco_raw_logs'::regclass) AS size")->size ?? 0);
            }
        } catch (Throwable) {
            $bytes = 0;
        }

        return [
            'raw_log_size_bytes' => $bytes,
            'raw_log_size_label' => $bytes > 0 ? number_format((int) round($bytes / 1048576, 2), 2).' MB' : 'n/a (not PostgreSQL or empty)',
            'opcache_reset' => $opcacheReset,
        ];
    }
}

if (! function_exists('zkteco_vd_spawn')) {
    function zkteco_vd_spawn(): bool
    {
        if (app()->bound('zkteco.vd.spawn')) {
            return (bool) call_user_func(app('zkteco.vd.spawn'));
        }
        if (app()->runningUnitTests()) {
            return true;
        }

        $php = zkteco_vd_php_binary();
        $artisan = base_path('artisan');
        $log = storage_path('logs/zkteco-reclaim-raw-log-disk.log');
        $cwd = base_path();
        if (! is_file($artisan) || ! is_file($php)) {
            return false;
        }
        $dir = dirname($log);
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($log, '['.date('c')."] vd spawn requested\n", FILE_APPEND);

        if (PHP_OS_FAMILY === 'Windows') {
            $cmd = sprintf(
                'start /B "" %s %s zkteco:reclaim-raw-log-disk --force >> %s 2>&1',
                escapeshellarg($php),
                escapeshellarg($artisan),
                escapeshellarg($log)
            );
            $handle = @popen($cmd, 'r');
            if (! is_resource($handle)) {
                return false;
            }
            pclose($handle);

            return true;
        }

        $cmd = sprintf(
            'nohup %s %s zkteco:reclaim-raw-log-disk --force >> %s 2>&1 < /dev/null &',
            escapeshellarg($php),
            escapeshellarg($artisan),
            escapeshellarg($log)
        );
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $log, 'a'],
            2 => ['file', $log, 'a'],
        ];
        $process = @proc_open($cmd, $descriptors, $pipes, $cwd);
        if (! is_resource($process)) {
            return false;
        }
        proc_close($process);

        return true;
    }
}

if (! function_exists('zkteco_vd_php_binary')) {
    function zkteco_vd_php_binary(): string
    {
        foreach (['/usr/local/bin/php', '/usr/bin/php', PHP_BINDIR.DIRECTORY_SEPARATOR.'php'] as $path) {
            if (is_file($path) && is_executable($path) && ! str_contains(basename($path), 'fpm')) {
                return $path;
            }
        }
        $binary = PHP_BINARY;
        if (str_contains($binary, 'php-fpm')) {
            $replaced = str_replace('php-fpm', 'php', $binary);
            if (is_file($replaced) && is_executable($replaced)) {
                return $replaced;
            }
        }

        return $binary;
    }
}

if (! function_exists('zkteco_vd_html')) {
    /**
     * @param  array<string, mixed>  $payload
     */
    function zkteco_vd_html(array $payload): string
    {
        $e = static fn (mixed $value): string => htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
        $error = session('error');
        $status = session('status');
        $token = $e(csrf_token());
        $reset = ! empty($payload['opcache_reset']) ? 'yes' : 'skipped (tests or unavailable)';
        $size = $e($payload['raw_log_size_label'] ?? 'n/a');

        $flash = '';
        if (is_string($error) && $error !== '') {
            $flash .= '<p class="rose">'.$e($error).'</p>';
        }
        if (is_string($status) && $status !== '') {
            $flash .= '<p class="ok">'.$e($status).'</p>';
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ZKTeco reclaim</title>
    <style>
        body { font-family: ui-sans-serif, system-ui, sans-serif; max-width: 42rem; margin: 2rem auto; padding: 0 1rem; color: #0f172a; }
        .rose { color: #9f1239; font-size: 0.95rem; font-weight: 600; }
        .muted { color: #64748b; font-size: 0.85rem; }
        .ok { color: #166534; font-size: 0.9rem; }
        .box { border: 1px solid #e2e8f0; border-radius: 0.75rem; padding: 1rem 1.25rem; }
        button { background: #be123c; color: #fff; border: 0; border-radius: 0.5rem; padding: 0.5rem 0.9rem; cursor: pointer; }
        label { display: flex; gap: 0.5rem; align-items: flex-start; margin: 1rem 0; font-size: 0.9rem; }
        a { color: #1d4ed8; }
    </style>
</head>
<body>
    <h1>ZKTeco disk reclaim</h1>
    <p class="muted">Daily prune only runs <code>VACUUM ANALYZE</code>, so dashboard MB may stay high after <code>Stored bodies: 0</code>. This page forks <code>php artisan zkteco:reclaim-raw-log-disk --force</code> (<code>VACUUM FULL</code>). Run when devices are quiet. The site may 502 until the exclusive lock is released. Do not overlap a running prune.</p>
    {$flash}
    <div class="box">
        <p><strong>zkteco_raw_logs allocated size: {$size}</strong></p>
        <p class="muted">opcache_reset this request: {$e($reset)}</p>
    </div>
    <form method="POST" action="/zkteco-vd.php">
        <input type="hidden" name="_token" value="{$token}">
        <label>
            <input type="checkbox" name="reclaim_acknowledged" value="1" required>
            <span>Devices are quiet. I understand VACUUM FULL can 502 the site for several minutes and that 2-day raw-log rows remain after size drops.</span>
        </label>
        <button type="submit">Confirm &amp; Run VACUUM FULL</button>
    </form>
    <p><a href="/zkteco/dashboard">Back to dashboard</a> · <a href="/zkteco-pc.php">Prune console</a></p>
</body>
</html>
HTML;
    }
}

$standalone = ! defined('ZKTECO_VD_VIA_LARAVEL');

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
        zkteco_vd_plain_error($e);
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
                return zkteco_vd_handle($request);
            });
    } catch (TokenMismatchException) {
        $response = redirect('/zkteco-vd.php')
            ->with('error', 'Session expired. Refresh and try again.');
    } catch (HttpException $e) {
        $response = $e->getStatusCode() === 403
            ? response('This action is unauthorized.', 403)
            : redirect('/login');
    } catch (Throwable $e) {
        zkteco_vd_plain_error($e);
        exit(1);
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

return zkteco_vd_handle(request());
