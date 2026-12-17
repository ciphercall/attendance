<?php

use App\Services\AccessControlService;
use App\Services\ZKTeco\ZktecoDatabaseMaintenanceService;
use App\Services\ZKTeco\ZktecoPruneProgress;
use App\Services\ZKTeco\ZktecoReclaimProgress;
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

if (! function_exists('zkteco_vr_log')) {
    function zkteco_vr_log(Throwable $e): void
    {
        $line = date('c').' '.$e::class.': '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine()."\n";
        $path = dirname(__DIR__).'/storage/logs/zkteco-vr.log';
        $dir = dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($path, $line, FILE_APPEND);
    }
}

if (! function_exists('zkteco_vr_plain_error')) {
    function zkteco_vr_plain_error(Throwable $e): void
    {
        zkteco_vr_log($e);
        if (! headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=UTF-8');
            header('Cache-Control: no-store');
        }
        $detail = $e::class.': '.$e->getMessage();

        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>ZKTeco reclaim</title></head><body>';
        echo '<h1>ZKTeco disk reclaim</h1>';
        echo '<p>Could not boot the reclaim status page.</p>';
        echo '<p><code>'.htmlspecialchars($detail, ENT_QUOTES, 'UTF-8').'</code></p>';
        echo '<p><a href="/login">Open login</a> · <a href="/zkteco/dashboard">Open dashboard</a></p>';
        echo '</body></html>';
    }
}

if (! function_exists('zkteco_vr_away')) {
    function zkteco_vr_away(Request $request, string $path): \Illuminate\Http\RedirectResponse
    {
        $root = rtrim($request->getSchemeAndHttpHost(), '/');
        if ($path === '' || ! str_starts_with($path, '/')) {
            $path = '/'.$path;
        }

        return redirect()->away($root.$path);
    }
}

if (! function_exists('zkteco_vr_mb')) {
    function zkteco_vr_mb(int $bytes): string
    {
        if ($bytes <= 0) {
            return 'n/a';
        }

        return number_format($bytes / 1048576, 2).' MB';
    }
}

if (! function_exists('zkteco_vr_log_tail')) {
    function zkteco_vr_log_tail(int $lines = 30): string
    {
        $path = storage_path('logs/zkteco-reclaim-raw-log-disk.log');
        if (! is_readable($path)) {
            return '';
        }
        $content = @file($path, FILE_IGNORE_NEW_LINES);
        if (! is_array($content) || $content === []) {
            return '';
        }

        return implode("\n", array_slice($content, -1 * max(1, $lines)));
    }
}

if (! function_exists('zkteco_vr_handle')) {
    function zkteco_vr_handle(Request $request): Response
    {
        $user = $request->user() ?? (function_exists('auth') ? auth()->user() : null);
        if ($user === null) {
            return zkteco_vr_away($request, '/login');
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
                return zkteco_vr_away($request, '/zkteco-vr.php')
                    ->with('error', 'Confirm the quiet-hours checklist first.');
            }

            if (app(ZktecoPruneProgress::class)->isActive()) {
                return zkteco_vr_away($request, '/zkteco-vr.php')
                    ->with('error', 'Daily prune is still running. Do not overlap reclaim.');
            }

            if (app(ZktecoReclaimProgress::class)->isActive()) {
                return zkteco_vr_away($request, '/zkteco-vr.php')
                    ->with('error', 'A reclaim is already waiting for the lock or running.');
            }

            if (! zkteco_vr_spawn()) {
                return zkteco_vr_away($request, '/zkteco-vr.php')
                    ->with('error', 'Could not start disk reclaim.');
            }

            return zkteco_vr_away($request, '/zkteco-vr.php')
                ->with('status', 'CLI spawn accepted. Stay on this page until the stage is done or failed. A 502 only happens if VACUUM FULL actually gets the exclusive lock.');
        }

        $payload = zkteco_vr_payload($opcacheReset);
        if ($request->query('format') === 'json' || $request->expectsJson()) {
            return response()->json($payload);
        }

        return response(zkteco_vr_html($payload), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}

if (! function_exists('zkteco_vr_payload')) {
    /**
     * @return array<string, mixed>
     */
    function zkteco_vr_payload(bool $opcacheReset): array
    {
        $progress = app(ZktecoReclaimProgress::class)->snapshot();
        $rawBytes = 0;
        $dbBytes = 0;
        try {
            $maintenance = app(ZktecoDatabaseMaintenanceService::class);
            $rawBytes = $maintenance->rawLogRelationSizeBytes();
            $dbBytes = $maintenance->databaseSizeBytes();
        } catch (Throwable) {
            $rawBytes = 0;
            $dbBytes = 0;
        }

        $started = $progress['started_at'] ?? null;
        $startedLabel = null;
        if (is_string($started) && $started !== '') {
            try {
                $tz = (string) config('app.timezone', 'Asia/Dhaka');
                $startedLabel = (new DateTimeImmutable($started))->setTimezone(new DateTimeZone($tz))->format('Y-m-d H:i:s');
            } catch (Throwable) {
                $startedLabel = $started;
            }
        }

        return [
            'opcache_reset' => $opcacheReset,
            'stage' => $progress['stage'] ?? 'idle',
            'stage_label' => $progress['stage_label'] ?? 'Disk reclaim idle',
            'message' => $progress['message'] ?? '',
            'error' => $progress['error'] ?? null,
            'started_at_label' => $startedLabel,
            'live_raw_bytes' => $rawBytes,
            'live_db_bytes' => $dbBytes,
            'before_raw_bytes' => (int) ($progress['before_raw_bytes'] ?? 0),
            'after_raw_bytes' => $progress['after_raw_bytes'],
            'before_db_bytes' => (int) ($progress['before_db_bytes'] ?? 0),
            'after_db_bytes' => $progress['after_db_bytes'],
            'log_tail' => zkteco_vr_log_tail(),
        ];
    }
}

if (! function_exists('zkteco_vr_spawn')) {
    function zkteco_vr_spawn(): bool
    {
        if (app()->bound('zkteco.vr.spawn')) {
            return (bool) call_user_func(app('zkteco.vr.spawn'));
        }
        if (app()->runningUnitTests()) {
            return true;
        }

        $php = zkteco_vr_php_binary();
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
        @file_put_contents($log, '['.date('c')."] vr spawn requested\n", FILE_APPEND);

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

if (! function_exists('zkteco_vr_php_binary')) {
    function zkteco_vr_php_binary(): string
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

if (! function_exists('zkteco_vr_html')) {
    /**
     * @param  array<string, mixed>  $payload
     */
    function zkteco_vr_html(array $payload): string
    {
        $e = static fn (mixed $value): string => htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
        $stage = (string) ($payload['stage'] ?? 'idle');
        $error = session('error');
        $status = session('status');
        $token = $e(csrf_token());
        $reset = ! empty($payload['opcache_reset']) ? 'yes' : 'skipped (tests or unavailable)';
        $refresh = in_array($stage, ['starting', 'waiting_lock'], true)
            ? '<meta http-equiv="refresh" content="5">'
            : '';
        $boxClass = $stage === 'failed' ? 'box box-failed' : 'box';
        $failLine = '';
        if ($stage === 'failed') {
            $detail = trim((string) ($payload['error'] ?? $payload['message'] ?? ''));
            if ($detail === '') {
                $detail = 'VACUUM FULL failed. Try again when devices are quiet.';
            }
            $failLine = '<p class="rose">'.$e($detail).'</p>';
        }
        $startedLine = '';
        if (! empty($payload['started_at_label'])) {
            $startedLine = '<p class="muted">Started '.$e($payload['started_at_label']).'</p>';
        }

        $afterRaw = $payload['after_raw_bytes'];
        $afterDb = $payload['after_db_bytes'];
        $beforeRawLabel = zkteco_vr_mb((int) ($payload['before_raw_bytes'] ?? 0));
        $beforeDbLabel = zkteco_vr_mb((int) ($payload['before_db_bytes'] ?? 0));
        $afterRawLabel = is_int($afterRaw) ? zkteco_vr_mb($afterRaw) : '—';
        $afterDbLabel = is_int($afterDb) ? zkteco_vr_mb($afterDb) : '—';
        $liveRaw = zkteco_vr_mb((int) ($payload['live_raw_bytes'] ?? 0));
        $liveDb = zkteco_vr_mb((int) ($payload['live_db_bytes'] ?? 0));
        $log = (string) ($payload['log_tail'] ?? '');
        $logBlock = $log !== ''
            ? '<pre class="log">'.$e($log).'</pre>'
            : '<p class="muted">No reclaim CLI log yet.</p>';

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
    {$refresh}
    <title>ZKTeco reclaim</title>
    <style>
        body { font-family: ui-sans-serif, system-ui, sans-serif; max-width: 42rem; margin: 2rem auto; padding: 0 1rem; color: #0f172a; }
        .rose { color: #9f1239; font-size: 0.95rem; font-weight: 600; }
        .muted { color: #64748b; font-size: 0.85rem; }
        .ok { color: #166534; font-size: 0.9rem; }
        .box { border: 1px solid #e2e8f0; border-radius: 0.75rem; padding: 1rem 1.25rem; }
        .box-failed { border-color: #be123c; background: #fff1f2; }
        button { background: #be123c; color: #fff; border: 0; border-radius: 0.5rem; padding: 0.5rem 0.9rem; cursor: pointer; }
        label { display: flex; gap: 0.5rem; align-items: flex-start; margin: 1rem 0; font-size: 0.9rem; }
        a { color: #1d4ed8; }
        .log { white-space: pre-wrap; font-size: 0.75rem; background: #f8fafc; padding: 0.75rem; border-radius: 0.5rem; overflow: auto; max-height: 16rem; }
    </style>
</head>
<body>
    <h1>ZKTeco disk reclaim</h1>
    <p class="muted">After GitHub apply, use this URL (not <code>/zkteco-vd.php</code> — that file is frozen in php-fpm and has no status). Forks <code>php artisan zkteco:reclaim-raw-log-disk --force</code>. Run when devices are quiet. A 502 only happens if VACUUM FULL actually gets the exclusive lock. Size does not drop on lock timeout. 2-day raw-log rows remain. Do not overlap a running prune.</p>
    {$flash}
    <div class="{$boxClass}">
        <p><strong>{$e($payload['stage_label'] ?? 'Disk reclaim idle')}</strong></p>
        {$failLine}
        {$startedLine}
        <p class="muted">{$e((string) ($payload['message'] ?? ''))}</p>
        <p>Live <code>zkteco_raw_logs</code>: <strong>{$e($liveRaw)}</strong> · Live database: <strong>{$e($liveDb)}</strong></p>
        <p class="muted">This run before → after raw: {$e($beforeRawLabel)} → {$e($afterRawLabel)} · database: {$e($beforeDbLabel)} → {$e($afterDbLabel)}</p>
        <p class="muted">opcache_reset this request: {$e($reset)}</p>
        {$logBlock}
    </div>
    <form method="POST" action="/zkteco-vr.php">
        <input type="hidden" name="_token" value="{$token}">
        <label>
            <input type="checkbox" name="reclaim_acknowledged" value="1" required>
            <span>Devices are quiet. I understand VACUUM FULL can 502 the site only if it gets the lock, lock timeout leaves size unchanged, and 2-day raw-log rows remain after size drops.</span>
        </label>
        <button type="submit">Confirm &amp; Run VACUUM FULL</button>
    </form>
    <p><a href="/zkteco/dashboard">Back to dashboard</a> · <a href="/zkteco-pc.php">Prune console</a></p>
</body>
</html>
HTML;
    }
}

$standalone = ! defined('ZKTECO_VR_VIA_LARAVEL');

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
        zkteco_vr_plain_error($e);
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
                return zkteco_vr_handle($request);
            });
    } catch (TokenMismatchException) {
        $response = zkteco_vr_away($request, '/zkteco-vr.php')
            ->with('error', 'Session expired. Refresh and try again.');
    } catch (HttpException $e) {
        $response = $e->getStatusCode() === 403
            ? response('This action is unauthorized.', 403)
            : zkteco_vr_away($request ?? Request::capture(), '/login');
    } catch (Throwable $e) {
        zkteco_vr_plain_error($e);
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

return zkteco_vr_handle(request());
