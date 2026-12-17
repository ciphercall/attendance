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
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

if (! function_exists('zkteco_du_log')) {
    function zkteco_du_log(string $line): void
    {
        $path = dirname(__DIR__).'/storage/logs/zkteco-du.log';
        $dir = dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($path, date('c').' '.$line."\n", FILE_APPEND);
    }
}

if (! function_exists('zkteco_du_plain_error')) {
    function zkteco_du_plain_error(Throwable $e): void
    {
        zkteco_du_log($e::class.': '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine());
        if (! headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=UTF-8');
            header('Cache-Control: no-store');
        }
        $detail = $e::class.': '.$e->getMessage();

        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>ZKTeco dump upload</title></head><body>';
        echo '<h1>ZKTeco dump upload error</h1>';
        echo '<p>Could not boot the dump upload page.</p>';
        echo '<p><code>'.htmlspecialchars($detail, ENT_QUOTES, 'UTF-8').'</code></p>';
        echo '<p><a href="/login">Open login</a> · <a href="/zkteco/dashboard">Open dashboard</a></p>';
        echo '</body></html>';
    }
}

if (! function_exists('zkteco_du_recovery_log_path')) {
    function zkteco_du_recovery_log_path(): string
    {
        return dirname(__DIR__).'/storage/logs/zkteco-recover-attendance.log';
    }
}

if (! function_exists('zkteco_du_log_tail')) {
    function zkteco_du_log_tail(int $lines = 20): ?string
    {
        $path = zkteco_du_recovery_log_path();
        if (! is_readable($path)) {
            return null;
        }
        $content = @file($path, FILE_IGNORE_NEW_LINES);
        if (! is_array($content) || $content === []) {
            return null;
        }

        return implode("\n", array_slice($content, -$lines));
    }
}

if (! function_exists('zkteco_du_php_binary')) {
    function zkteco_du_php_binary(): string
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

if (! function_exists('zkteco_du_spawn_recovery')) {
    function zkteco_du_spawn_recovery(string $dumpPath): bool
    {
        if (app()->bound('zkteco.du.spawn')) {
            return (bool) call_user_func(app('zkteco.du.spawn'), $dumpPath);
        }
        if (app()->runningUnitTests()) {
            return true;
        }

        $php = zkteco_du_php_binary();
        $artisan = base_path('artisan');
        $log = zkteco_du_recovery_log_path();
        $cwd = base_path();
        if (! is_file($artisan) || ! is_file($php) || ! is_file($dumpPath)) {
            return false;
        }
        $dir = dirname($log);
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents(
            $log,
            '['.date('c')."] du spawn requested dump=".basename($dumpPath)."\n",
            FILE_APPEND
        );

        $args = sprintf(
            '%s %s zkteco:recover-attendance-from-dump --force --dump=%s',
            escapeshellarg($php),
            escapeshellarg($artisan),
            escapeshellarg($dumpPath)
        );

        if (PHP_OS_FAMILY === 'Windows') {
            $cmd = sprintf('start /B "" %s >> %s 2>&1', $args, escapeshellarg($log));
            $handle = @popen($cmd, 'r');
            if (! is_resource($handle)) {
                return false;
            }
            pclose($handle);

            return true;
        }

        $cmd = sprintf('nohup %s >> %s 2>&1 < /dev/null &', $args, escapeshellarg($log));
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

if (! function_exists('zkteco_du_html')) {
    function zkteco_du_html(?string $message, string $messageClass, bool $opcacheReset, ?string $logTail = null): string
    {
        $token = htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8');
        $statusLine = $message ?? 'opcache_reset this request: '.($opcacheReset ? 'yes' : 'no');
        $logBlock = '';
        if ($logTail !== null && $logTail !== '') {
            $logBlock = '<h2>Recovery log (last lines)</h2><pre style="background:#f8fafc;border:1px solid #e2e8f0;padding:12px;border-radius:6px;overflow:auto;max-height:320px;font-size:12px">'
                .htmlspecialchars($logTail, ENT_QUOTES, 'UTF-8')
                .'</pre><p class="muted">Refresh this page to see newer lines in <code>storage/logs/zkteco-recover-attendance.log</code>.</p>';
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>ZKTeco dump upload</title>
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <style>
        body{font-family:system-ui,sans-serif;max-width:760px;margin:32px auto;padding:0 16px;color:#0f172a}
        code{background:#f1f5f9;padding:2px 6px;border-radius:4px}
        .ok{color:#15803d}.warn{color:#b45309}.err{color:#b91c1c}.muted{color:#64748b}
        label{display:block;margin:12px 0 6px;font-weight:600}
    </style>
</head>
<body>
    <h1>ZKTeco dump upload</h1>
    <p class="{$messageClass}">{$statusLine}</p>
    {$logBlock}
    <form method="POST" enctype="multipart/form-data">
        <input type="hidden" name="_token" value="{$token}">
        <label for="dump">PostgreSQL custom-format dump (max 512 MB)</label>
        <input id="dump" type="file" name="dump" accept=".dump,application/octet-stream" required style="display:block;width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:6px">
        <label style="margin-top:16px"><input type="checkbox" name="run_recovery" value="1" checked> Start zkteco:recover-attendance-from-dump --force in background after upload</label>
        <button type="submit" style="margin-top:16px;padding:10px 20px;background:#0ea5e9;color:white;border:0;border-radius:6px;font-weight:600">Upload &amp; recover</button>
    </form>
    <p>Latest dumps kept under <code>storage/app/dumps/</code> (max 3, older pruned automatically). Recovery runs as a detached CLI process; this page returns immediately.</p>
    <p><a href="/login">Open login</a> · <a href="/zkteco/dashboard">Open dashboard</a></p>
</body>
</html>
HTML;
    }
}

if (! function_exists('zkteco_du_handle')) {
    function zkteco_du_handle(Request $request): Response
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

        $dumpsDir = dirname(__DIR__).'/storage/app/dumps';
        if (! is_dir($dumpsDir)) {
            @mkdir($dumpsDir, 0775, true);
        }

        $message = null;
        $messageClass = 'ok';

        if ($request->isMethod('POST')) {
            try {
                $uploaded = $request->files->get('dump');
                if ($uploaded === null) {
                    $message = 'No file received. Choose a .dump file under 512 MB.';
                    $messageClass = 'warn';
                } else {
                    $size = $uploaded->getSize() ?: 0;
                    if ($size <= 0) {
                        $message = 'Uploaded file is empty.';
                        $messageClass = 'err';
                    } elseif ($size > 512 * 1024 * 1024) {
                        $message = 'File too large (&gt;512 MB). Use a partial dump with --table=public.new_attendance_requests.';
                        $messageClass = 'err';
                    } else {
                        $clientName = (string) $uploaded->getClientOriginalName();
                        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $clientName) ?: 'upload.dump';
                        $stored = $dumpsDir.'/zkteco-recovery-'.date('Ymd-His').'-'.bin2hex(random_bytes(3)).'.dump';
                        $tmp = $uploaded->getPathname();
                        $peek = @file_get_contents($tmp, false, null, 0, 5);
                        if ($peek !== 'PGDMP') {
                            $message = 'Not a PostgreSQL custom-format dump (missing PGDMP magic). Re-export with pg_dump -Fc.';
                            $messageClass = 'err';
                        } else {
                            if (! @rename($tmp, $stored)) {
                                if (! @copy($tmp, $stored)) {
                                    $message = 'Could not persist the upload. Check storage permissions.';
                                    $messageClass = 'err';
                                } else {
                                    @unlink($tmp);
                                }
                            }
                            if (file_exists($stored)) {
                                @chmod($stored, 0644);
                                $message = 'Uploaded '.htmlspecialchars($safeName, ENT_QUOTES, 'UTF-8')
                                    .' as '.basename($stored).' ('.number_format($size / 1024 / 1024, 1).' MB).';

                                zkteco_du_prune_old_dumps($dumpsDir, 3);

                                if ($request->boolean('run_recovery')) {
                                    if (zkteco_du_spawn_recovery($stored)) {
                                        $message .= '<br>Recovery started in background. Refresh this page or check <code>storage/logs/zkteco-recover-attendance.log</code>.';
                                    } else {
                                        $message .= '<br><strong>Could not start background recovery.</strong> Run <code>php artisan zkteco:recover-attendance-from-dump --force --dump='
                                            .htmlspecialchars($stored, ENT_QUOTES, 'UTF-8').'</code> from CLI.';
                                        $messageClass = 'warn';
                                    }
                                }
                            }
                        }
                    }
                }
            } catch (Throwable $e) {
                zkteco_du_log('upload '.$e::class.': '.$e->getMessage());
                $message = 'Upload failed: '.htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
                $messageClass = 'err';
            }
        }

        $logTail = zkteco_du_log_tail();

        return response(zkteco_du_html($message, $messageClass, $opcacheReset, $logTail), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}

if (! function_exists('zkteco_du_prune_old_dumps')) {
    function zkteco_du_prune_old_dumps(string $dir, int $keep): void
    {
        $files = glob($dir.'/zkteco-recovery-*.dump') ?: [];
        if (count($files) <= $keep) {
            return;
        }
        usort($files, fn (string $a, string $b) => filemtime($b) <=> filemtime($a));
        foreach (array_slice($files, $keep) as $stale) {
            @unlink($stale);
            zkteco_du_log('pruned stale dump: '.$stale);
        }
    }
}

$standalone = ! defined('ZKTECO_DUMP_UPLOAD_VIA_LARAVEL');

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
        zkteco_du_plain_error($e);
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
                return zkteco_du_handle($request);
            });
    } catch (TokenMismatchException) {
        $response = redirect('/zkteco-du.php')
            ->with('error', 'Session expired. Refresh and try again.');
    } catch (HttpException $e) {
        $response = $e->getStatusCode() === 403
            ? response('This action is unauthorized.', 403)
            : redirect('/login');
    } catch (Throwable $e) {
        zkteco_du_plain_error($e);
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

return zkteco_du_handle(request());
