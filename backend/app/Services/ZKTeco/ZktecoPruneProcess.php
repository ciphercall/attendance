<?php

namespace App\Services\ZKTeco;

use App\Services\AccessControlService;
use App\Support\SafeCache;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class ZktecoPruneProcess
{
    public const MISSING_ABORT_REASON = 'No abort reason recorded (stale worker or killed job).';

    /**
     * Overlay Redis abort fields onto a (possibly stale Livewire) snapshot.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public static function overlayProgress(array $snapshot): array
    {
        $raw = SafeCache::get(ZktecoPruneProgress::CACHE_KEY);
        if (! is_array($raw) || (string) ($raw['stage'] ?? '') !== 'aborted') {
            return $snapshot;
        }

        $reason = trim((string) ($raw['abort_reason'] ?? $snapshot['abort_reason'] ?? ''));
        $startedAt = $raw['started_at'] ?? $snapshot['started_at'] ?? null;

        $snapshot['stage'] = 'aborted';
        $snapshot['stage_label'] = ZktecoPruneProgress::STAGES['aborted']['label'];
        $snapshot['active'] = false;
        $snapshot['abort_reason'] = $reason !== '' ? $reason : null;
        $snapshot['abort_reason_label'] = self::abortReasonLabel($reason);
        $snapshot['started_at'] = $startedAt;
        $snapshot['started_at_label'] = self::startedAtLabel($startedAt);
        if ((int) ($snapshot['total'] ?? 0) <= 0) {
            $snapshot['current'] = 1;
            $snapshot['total'] = 1;
            $snapshot['overall_percent'] = 95;
        }

        return $snapshot;
    }

    public static function abortReasonLabel(string $reason): string
    {
        if ($reason === '') {
            return self::MISSING_ABORT_REASON;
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

    public function handlePublicRequest(Request $request): Response
    {
        if (! $request->isMethod('POST')) {
            return redirect()->route('zkteco.dashboard');
        }

        $user = $request->user() ?? auth()->user();
        if ($user === null) {
            return redirect()->guest(route('login'));
        }

        if (! app(AccessControlService::class)->userCan($user, 'zkteco.dashboard.maintenance')) {
            return response('This action is unauthorized.', 403);
        }

        if (! $request->boolean('maintenance_acknowledged')) {
            return redirect()->route('zkteco.dashboard')
                ->with('error', 'Confirm the prune checklist first.');
        }

        return $this->queueFromDashboard();
    }

    public function queueFromDashboard(): RedirectResponse
    {
        $progress = app(ZktecoPruneProgress::class);
        if ($progress->isActive()) {
            return redirect()->route('zkteco.dashboard')
                ->with('error', 'Daily prune is already running. Wait for it to finish before starting another.');
        }

        if (! $this->startDetached()) {
            return redirect()->route('zkteco.dashboard')
                ->with('error', 'Could not start daily prune.');
        }

        $progress->stage('queued');

        return redirect()->route('zkteco.dashboard')
            ->with('status', 'Daily prune started in a new process. Watch the progress bar. Database size drops only after VACUUM FULL.');
    }

    public function startDetached(): bool
    {
        if (app()->runningUnitTests()) {
            return true;
        }

        $php = $this->cliPhpBinary();
        $artisan = base_path('artisan');
        $log = storage_path('logs/zkteco-prune-data.log');
        $cwd = base_path();

        if (! is_file($artisan) || ! is_file($php)) {
            Log::error('zkteco prune spawn missing php or artisan', [
                'php' => $php,
                'artisan' => $artisan,
            ]);

            return false;
        }

        if (PHP_OS_FAMILY !== 'Windows' && ! is_executable($php)) {
            Log::error('zkteco prune spawn php is not executable', ['php' => $php]);

            return false;
        }

        $this->ensureLogFile($log);

        if (PHP_OS_FAMILY === 'Windows') {
            $cmd = sprintf(
                'start /B "" %s %s zkteco:prune-data >> %s 2>&1',
                escapeshellarg($php),
                escapeshellarg($artisan),
                escapeshellarg($log)
            );
            $handle = @popen($cmd, 'r');
            if (! is_resource($handle)) {
                Log::error('zkteco prune spawn popen failed', ['cmd' => $cmd]);

                return false;
            }
            pclose($handle);
            Log::info('zkteco prune spawned', ['php' => $php, 'os' => 'windows']);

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
            Log::error('zkteco prune spawn proc_open failed', ['cmd' => $cmd]);

            return false;
        }
        proc_close($process);
        Log::info('zkteco prune spawned', ['php' => $php, 'log' => $log]);

        return true;
    }

    private function cliPhpBinary(): string
    {
        $candidates = [
            '/usr/local/bin/php',
            '/usr/bin/php',
            PHP_BINDIR.DIRECTORY_SEPARATOR.'php',
        ];

        foreach ($candidates as $path) {
            if (is_string($path) && $path !== '' && is_file($path) && is_executable($path)) {
                $base = basename($path);
                if (! str_contains($base, 'fpm')) {
                    return $path;
                }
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

    private function ensureLogFile(string $log): void
    {
        $dir = dirname($log);
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($log, '['.now()->toIso8601String()."] spawn requested\n", FILE_APPEND);
    }

    private static function startedAtLabel(mixed $startedAt): ?string
    {
        if ($startedAt === null || $startedAt === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $startedAt)
                ->timezone((string) config('app.timezone', 'Asia/Dhaka'))
                ->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }
}
