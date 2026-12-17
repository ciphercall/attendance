<?php

namespace App\Console\Commands;

use App\Services\ZKTeco\AttendanceRepairGate;
use App\Services\ZKTeco\ZktecoDeployStamps;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

class ZktecoRepairAfterDeploySha extends Command
{
    protected $signature = 'zkteco:repair-after-deploy-sha
                            {--force : Run repair even when SHA marker matches}';

    protected $description = 'When .zkteco-backend-sha changes after GitHub apply, rebuild attendance from live punches';

    public const MARKER_RELATIVE = '.zkteco-attendance-repaired-sha';

    public function handle(ZktecoDeployStamps $stamps, AttendanceRepairGate $repairGate): int
    {
        if (! config('zkteco.attendance_repair.enabled', true)) {
            $this->line('Attendance repair disabled; skip.');

            return self::SUCCESS;
        }

        if (! config('zkteco.attendance_repair.after_deploy_sha', true) && ! $this->option('force')) {
            $this->line('After-deploy SHA repair disabled; skip.');

            return self::SUCCESS;
        }

        $snapshot = $stamps->snapshot();
        $sha = $snapshot['backend_short'] ?? null;
        if ($sha === null || $sha === '') {
            $this->line('No backend deploy SHA yet; skip.');

            return self::SUCCESS;
        }

        $markerPath = storage_path('app/'.self::MARKER_RELATIVE);
        $previous = is_readable($markerPath)
            ? strtolower(preg_replace('/[^0-9a-f]/', '', (string) file_get_contents($markerPath)) ?? '')
            : '';
        $previousShort = strlen($previous) >= 7 ? substr($previous, 0, 7) : '';

        if (! $this->option('force') && $previousShort === $sha) {
            return self::SUCCESS;
        }

        $days = max(1, (int) config('zkteco.attendance_repair.days', 14));
        $this->info(sprintf('Deploy SHA %s (was %s); repairing attendance days=%d', $sha, $previousShort !== '' ? $previousShort : 'none', $days));

        $ok = $repairGate->repairBeforeDelete(enrich: false);
        if (! $ok) {
            $detail = $repairGate->lastFailureDetail() ?? 'unknown';
            $this->error('Attendance repair failed: '.$detail);
            Log::warning('zkteco:repair-after-deploy-sha failed', [
                'sha' => $sha,
                'detail' => $detail,
            ]);

            return self::FAILURE;
        }

        $recoveryStats = $this->runDumpRecovery($sha);

        $dir = dirname($markerPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($markerPath, $sha.PHP_EOL);
        Log::info('zkteco:repair-after-deploy-sha ok', [
            'sha' => $sha,
            'days' => $days,
            'recovery' => $recoveryStats,
        ]);
        $this->info('Marked attendance repaired for SHA '.$sha);

        return self::SUCCESS;
    }

    /**
     * Best-effort: re-run `zkteco:recover-attendance-from-dump --force` after each SHA change
     * so future applies self-heal lost in/out. Failures here never block the SHA gate.
     *
     * @return array<string, mixed>
     */
    private function runDumpRecovery(string $sha): array
    {
        if (! (bool) config('zkteco.recovery_from_dump.enabled', true)) {
            return ['skipped' => 'recovery_disabled'];
        }

        $dumpPath = (string) config('zkteco.recovery_from_dump.dump_path', 'storage/app/dumps/zkteco-latest.dump');
        $absolute = str_starts_with($dumpPath, DIRECTORY_SEPARATOR) || preg_match('/^[A-Za-z]:[\\\\\/]/', $dumpPath)
            ? $dumpPath
            : base_path($dumpPath);

        if (! is_readable($absolute)) {
            $this->line("Recovery: dump not present at $absolute; skipping.");

            return ['skipped' => 'dump_missing', 'path' => $absolute];
        }

        $exit = Artisan::call('zkteco:recover-attendance-from-dump', ['--force' => true, '--dump' => $absolute]);
        $output = trim(Artisan::output());
        $this->line("Recovery exit=$exit: $output");

        return [
            'exit' => $exit,
            'output' => $output,
            'sha' => $sha,
        ];
    }
}
