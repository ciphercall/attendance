<?php

use App\Services\AccessControlService;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

if (! function_exists('zkteco_prune_console_handle')) {
    function zkteco_prune_console_handle(Request $request): Response
    {
        $user = $request->user() ?? auth()->user();
        if ($user === null) {
            return redirect()->guest(route('login'));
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
            if (! $request->boolean('maintenance_acknowledged')) {
                return redirect('/zkteco-prune-console.php')
                    ->with('error', 'Confirm the prune checklist first.');
            }

            $raw = zkteco_prune_console_raw();
            $stage = (string) ($raw['stage'] ?? 'idle');
            if (! in_array($stage, ['idle', 'done', 'aborted', ''], true)) {
                return redirect('/zkteco-prune-console.php')
                    ->with('error', 'Daily prune is already running. Wait for it to finish before starting another.');
            }

            if (! zkteco_prune_console_spawn()) {
                return redirect('/zkteco-prune-console.php')
                    ->with('error', 'Could not start daily prune.');
            }

            $now = now()->toIso8601String();
            Cache::put('zkteco.prune.progress', [
                'stage' => 'queued',
                'current' => 0,
                'total' => 0,
                'message' => 'Queued daily prune',
                'started_at' => $now,
                'updated_at' => $now,
                'abort_reason' => null,
            ], 21600);

            return redirect()->route('zkteco.dashboard')
                ->with('status', 'Daily prune started in a new CLI process. php-fpm opcache was reset for later dashboard loads. Database size drops only after VACUUM FULL.');
        }

        $payload = zkteco_prune_console_payload($opcacheReset);
        if ($request->query('format') === 'json' || $request->expectsJson()) {
            return response()->json($payload);
        }

        return response(zkteco_prune_console_html($payload), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
        ]);
    }
}

if (! function_exists('zkteco_prune_console_raw')) {
    /**
     * @return array<string, mixed>
     */
    function zkteco_prune_console_raw(): array
    {
        $raw = Cache::get('zkteco.prune.progress');

        return is_array($raw) ? $raw : [];
    }
}

if (! function_exists('zkteco_prune_console_payload')) {
    /**
     * @return array<string, mixed>
     */
    function zkteco_prune_console_payload(bool $opcacheReset): array
    {
        $raw = zkteco_prune_console_raw();
        $stage = (string) ($raw['stage'] ?? 'idle');
        if ($stage === '') {
            $stage = 'idle';
        }
        $reason = trim((string) ($raw['abort_reason'] ?? ''));
        $startedAt = $raw['started_at'] ?? null;
        $bodies = 0;
        try {
            $bodies = (int) DB::table('zkteco_raw_logs')->whereNotNull('raw_body')->count();
        } catch (Throwable) {
            $bodies = 0;
        }

        return [
            'stage' => $stage,
            'stage_label' => match ($stage) {
                'idle' => 'Daily prune idle',
                'queued' => 'Queued daily prune',
                'aborted' => 'Daily prune aborted',
                'done' => 'Daily prune completed',
                default => $stage,
            },
            'abort_reason' => $reason !== '' ? $reason : null,
            'abort_reason_label' => $stage === 'aborted' ? zkteco_prune_console_abort_label($reason) : null,
            'started_at' => $startedAt,
            'started_at_label' => zkteco_prune_console_started_label($startedAt),
            'current' => (int) ($raw['current'] ?? 0),
            'total' => (int) ($raw['total'] ?? 0),
            'stored_bodies' => $bodies,
            'backend_sha' => zkteco_prune_console_sha('.zkteco-backend-sha'),
            'frontend_sha' => zkteco_prune_console_sha('.zkteco-frontend-sha'),
            'opcache_reset' => $opcacheReset,
        ];
    }
}

if (! function_exists('zkteco_prune_console_abort_label')) {
    function zkteco_prune_console_abort_label(string $reason): string
    {
        if ($reason === '') {
            return 'No abort reason recorded (stale worker or killed job).';
        }
        if (str_starts_with($reason, 'attendance_repair_failed')) {
            $detail = trim(ltrim(substr($reason, strlen('attendance_repair_failed')), ': '));
            $label = 'Attendance date repair failed. Telemetry was not deleted.';

            return $detail !== '' ? $label.' '.$detail : $label;
        }

        return match ($reason) {
            'backfill_failed' => 'Analytics backfill failed.',
            'unknown' => 'Stopped before completion.',
            default => $reason,
        };
    }
}

if (! function_exists('zkteco_prune_console_started_label')) {
    function zkteco_prune_console_started_label(mixed $startedAt): ?string
    {
        if ($startedAt === null || $startedAt === '') {
            return null;
        }
        try {
            $tz = (string) config('app.timezone', 'Asia/Dhaka');

            return (new DateTimeImmutable((string) $startedAt))->setTimezone(new DateTimeZone($tz))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }
}

if (! function_exists('zkteco_prune_console_sha')) {
    function zkteco_prune_console_sha(string $relative): ?string
    {
        $path = base_path($relative);
        if (! is_readable($path)) {
            return null;
        }
        $raw = strtolower(preg_replace('/[^0-9a-f]/', '', (string) file_get_contents($path)) ?? '');
        if (strlen($raw) < 7) {
            return null;
        }

        return substr($raw, 0, 7);
    }
}

if (! function_exists('zkteco_prune_console_spawn')) {
    function zkteco_prune_console_spawn(): bool
    {
        if (app()->bound('zkteco.prune.console.spawn')) {
            return (bool) call_user_func(app('zkteco.prune.console.spawn'));
        }
        if (app()->runningUnitTests()) {
            return true;
        }

        $php = zkteco_prune_console_php_binary();
        $artisan = base_path('artisan');
        $log = storage_path('logs/zkteco-prune-data.log');
        $cwd = base_path();
        if (! is_file($artisan) || ! is_file($php)) {
            return false;
        }
        $dir = dirname($log);
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($log, '['.date('c')."] console spawn requested\n", FILE_APPEND);

        if (PHP_OS_FAMILY === 'Windows') {
            $cmd = sprintf(
                'start /B "" %s %s zkteco:prune-data >> %s 2>&1',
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
            'nohup %s %s zkteco:prune-data >> %s 2>&1 < /dev/null &',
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

if (! function_exists('zkteco_prune_console_php_binary')) {
    function zkteco_prune_console_php_binary(): string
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

if (! function_exists('zkteco_prune_console_html')) {
    /**
     * @param  array<string, mixed>  $payload
     */
    function zkteco_prune_console_html(array $payload): string
    {
        $e = static fn (mixed $value): string => htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
        $stage = (string) ($payload['stage'] ?? 'idle');
        $error = session('error');
        $status = session('status');
        $abortLine = '';
        if ($stage === 'aborted') {
            $label = (string) ($payload['abort_reason_label'] ?? 'No abort reason recorded (stale worker or killed job).');
            $abortLine = '<p class="rose">'.$e($label).'</p>';
        }
        $startedLine = '';
        if ($stage === 'aborted' && filled($payload['started_at_label'] ?? null)) {
            $startedLine = '<p class="muted">Started '.$e($payload['started_at_label']).'</p>';
        }
        $backend = $payload['backend_sha'] ? 'Backend '.$payload['backend_sha'] : 'Backend: waiting for GitHub apply';
        $frontend = $payload['frontend_sha'] ? 'Frontend '.$payload['frontend_sha'] : 'Frontend: waiting for GitHub apply';
        $token = $e(csrf_token());
        $current = number_format((int) ($payload['current'] ?? 0));
        $total = number_format((int) ($payload['total'] ?? 0));
        $bodies = number_format((int) ($payload['stored_bodies'] ?? 0));
        $reset = ! empty($payload['opcache_reset']) ? 'yes' : 'skipped (tests or unavailable)';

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
    <title>ZKTeco prune console</title>
    <style>
        body { font-family: ui-sans-serif, system-ui, sans-serif; max-width: 42rem; margin: 2rem auto; padding: 0 1rem; color: #0f172a; }
        .rose { color: #9f1239; font-size: 0.9rem; }
        .muted { color: #64748b; font-size: 0.85rem; }
        .ok { color: #166534; font-size: 0.9rem; }
        .box { border: 1px solid #e2e8f0; border-radius: 0.75rem; padding: 1rem 1.25rem; }
        button { background: #be123c; color: #fff; border: 0; border-radius: 0.5rem; padding: 0.5rem 0.9rem; cursor: pointer; }
        button:disabled { opacity: 0.5; cursor: not-allowed; }
        label { display: flex; gap: 0.5rem; align-items: flex-start; margin: 1rem 0; font-size: 0.9rem; }
        a { color: #1d4ed8; }
    </style>
</head>
<body>
    <h1>ZKTeco prune console</h1>
    <p class="muted">This URL is a new php-fpm script. Opening it resets opcache for later dashboard loads. Confirm forks <code>php artisan zkteco:prune-data</code> as CLI (not the queue worker). Timeline pink bars are iClock <code>/iclock/querydata</code>, not this abort UI.</p>
    {$flash}
    <div class="box">
        <p><strong>{$e($payload['stage_label'] ?? 'Daily prune idle')}</strong></p>
        {$abortLine}
        {$startedLine}
        <p class="muted">{$current} / {$total} · Stored bodies: {$bodies}</p>
        <p class="muted">{$e($backend)} · {$e($frontend)}</p>
        <p class="muted">opcache_reset this request: {$e($reset)}</p>
    </div>
    <form method="POST" action="/zkteco-prune-console.php">
        <input type="hidden" name="_token" value="{$token}">
        <label>
            <input type="checkbox" name="maintenance_acknowledged" value="1" required>
            <span>I understand repair runs first, telemetry older than 2 days can be deleted, leftover raw_body values will be nulled, and this must not overlap another prune.</span>
        </label>
        <button type="submit">Confirm &amp; Run CLI prune</button>
    </form>
    <p><a href="/zkteco/dashboard">Back to dashboard</a> (hard-refresh after this page so the rose abort line appears there).</p>
</body>
</html>
HTML;
    }
}

$standalone = ! defined('ZKTECO_PRUNE_CONSOLE_VIA_LARAVEL');

if ($standalone) {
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
                return zkteco_prune_console_handle($request);
            });
    } catch (TokenMismatchException) {
        $response = redirect('/zkteco-prune-console.php')
            ->with('error', 'Session expired. Refresh and try again.');
    } catch (HttpException $e) {
        $response = $e->getStatusCode() === 403
            ? response('This action is unauthorized.', 403)
            : redirect()->guest(route('login'));
    } catch (Throwable $e) {
        report($e);
        $response = redirect('/zkteco-prune-console.php')
            ->with('error', 'Could not open prune console.');
    }

    if (! $response instanceof Response) {
        $response = response((string) $response);
    }

    $response->send();
    $kernel->terminate($request, $response);

    return $response;
}

return zkteco_prune_console_handle(request());
