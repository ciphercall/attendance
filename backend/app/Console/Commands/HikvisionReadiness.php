<?php

namespace App\Console\Commands;

use App\Models\AttendanceDevice;
use App\Models\HikvisionAccessEvent;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;
use App\Models\HikvisionRawLog;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

class HikvisionReadiness extends Command
{
    protected $signature = 'hikvision:readiness {--json : Print the checks as JSON}';

    protected $description = 'Verify that the Hikvision PushSDK integration is deployed and ready';

    public function handle(): int
    {
        $checks = [
            'feature_enabled' => (bool) config('hikvision.enabled', true),
            'tables_present' => $this->tablesPresent(),
            'migrations_applied' => $this->migrationsApplied(),
            'routes_registered' => $this->routesRegistered(),
            'platform_password_set' => $this->platformPasswordSet(),
            'schedule_registered' => $this->scheduleRegistered(),
            'attendance_repair_scheduled' => $this->attendanceRepairScheduled(),
            'access_events_received' => $this->accessEventsReceived(),
        ];

        $devices = HikvisionDevice::query()->count();
        $approved = AttendanceDevice::query()
            ->where('device_type', 'hikvision')
            ->where('status', 'approved')
            ->where('sector_id', '>', 0)
            ->count();
        $pendingCommands = HikvisionDeviceCommand::query()
            ->whereIn('status', ['pending', 'sent'])
            ->count();
        $rawLogs = Schema::hasTable('hikvision_raw_logs') ? HikvisionRawLog::query()->count() : 0;

        $ready = ! in_array(false, $checks, true);
        $pushServer = $this->pushServer();

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'ready' => $ready,
                'checks' => $checks,
                'push_server' => $pushServer,
                'push_key_source' => config('hikvision.auth.password_source', 'config'),
                'devices' => $devices,
                'approved_with_sector' => $approved,
                'pending_commands' => $pendingCommands,
                'raw_logs' => $rawLogs,
                'next_steps' => $this->nextSteps($checks, $approved, $pushServer),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $ready ? self::SUCCESS : self::FAILURE;
        }

        $this->components->info('Hikvision PushSDK readiness');
        foreach ($checks as $label => $ok) {
            $this->components->twoColumnDetail(
                str_replace('_', ' ', $label),
                $ok ? '<fg=green>OK</>' : '<fg=red>FAIL</>'
            );
        }

        $this->newLine();
        $this->line('Device: '.$devices.' (approved with sector: '.$approved.')');
        $this->line('Pending commands: '.$pendingCommands);
        $this->line('Raw logs: '.$rawLogs);
        $this->line(sprintf(
            'PushSDK server: %s, port %d, protocol %s, path /%s/{DEVID}/...',
            $pushServer['host'],
            $pushServer['port'],
            $pushServer['protocol'],
            $pushServer['path_prefix']
        ));
        $this->line('PushSDK key source: '.config('hikvision.auth.password_source', 'config'));

        foreach ($this->nextSteps($checks, $approved, $pushServer) as $step) {
            $this->warn($step);
        }

        return $ready ? self::SUCCESS : self::FAILURE;
    }

    private function platformPasswordSet(): bool
    {
        if ((string) config('hikvision.auth.password', '') !== '' || (bool) config('hikvision.auth.allow_unauthenticated', false)) {
            return true;
        }

        return HikvisionDevice::query()
            ->whereNotNull('push_password')
            ->get()
            ->contains(static fn (HikvisionDevice $device): bool => (string) $device->push_password !== '');
    }

    private function tablesPresent(): bool
    {
        foreach ([
            'hikvision_devices',
            'hikvision_raw_logs',
            'hikvision_device_users',
            'hikvision_access_events',
            'hikvision_device_commands',
            'device_user_templates',
            'device_user_sync_states',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                return false;
            }
        }

        return true;
    }

    private function migrationsApplied(): bool
    {
        if (! Schema::hasTable('migrations')) {
            return false;
        }

        return DB::table('migrations')->whereIn('migration', [
            '2026_11_11_000001_create_hikvision_tables',
            '2026_11_11_000002_create_device_sync_tables',
        ])->count() === 2;
    }

    private function routesRegistered(): bool
    {
        foreach ([
            'hikvision.push.auth-info',
            'hikvision.push.login',
            'hikvision.push.command-request',
            'hikvision.push.command-result',
            'hikvision.push.event',
            'hikvision.push.logout',
            'hikvision.push.health',
        ] as $name) {
            if (! Route::has($name)) {
                return false;
            }
        }

        return true;
    }

    private function scheduleRegistered(): bool
    {
        return $this->commandIsScheduled('hikvision:prune');
    }

    private function attendanceRepairScheduled(): bool
    {
        return $this->commandIsScheduled('hikvision:repair-attendance-requests');
    }

    private function commandIsScheduled(string $command): bool
    {
        foreach (app(Schedule::class)->events() as $event) {
            if (str_contains((string) ($event->command ?? ''), $command)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A registered device alone does not prove attendance works. This requires at
     * least one event the classifier accepted as an access punch.
     */
    private function accessEventsReceived(): bool
    {
        if (! Schema::hasTable('hikvision_access_events')) {
            return false;
        }

        return HikvisionAccessEvent::query()
            ->where('event_category', 'access')
            ->whereNotNull('employee_id')
            ->exists();
    }

    /**
     * @return array{host: string, port: int, protocol: string, path_prefix: string}
     */
    private function pushServer(): array
    {
        $appUrl = (string) config('app.url', '');
        $scheme = strtolower((string) (parse_url($appUrl, PHP_URL_SCHEME) ?: 'https'));
        $host = (string) (parse_url($appUrl, PHP_URL_HOST) ?: 'attendance.ciphercall.dev');

        return [
            'host' => $host,
            'port' => $scheme === 'https' ? 443 : 80,
            'protocol' => strtoupper($scheme),
            'path_prefix' => trim((string) config('hikvision.prefix', 'iot'), '/'),
        ];
    }

    /**
     * @param  array<string, bool>  $checks
     * @param  array{host: string, port: int, protocol: string, path_prefix: string}  $pushServer
     * @return list<string>
     */
    private function nextSteps(array $checks, int $approved, array $pushServer): array
    {
        $steps = [
            sprintf(
                'Terminal PushSDK: server %s, HTTPS port %d, protocol %s, User Name %s. No Device ID field; the terminal serial is sent automatically.',
                $pushServer['host'],
                $pushServer['port'],
                $pushServer['protocol'],
                (string) config('hikvision.auth.username', 'admin')
            ),
            'Terminal Password: php artisan hikvision:push-key --show (source: '.config('hikvision.auth.password_source', 'config').').',
        ];

        if (! ($checks['platform_password_set'] ?? false)) {
            $steps[] = 'No PushSDK key is available. Set HIKVISION_PUSH_PASSWORD, then rebuild config.';
        } elseif (config('hikvision.auth.password_source') === 'config') {
            $steps[] = 'The PushSDK password is the code default; keep the repository private and rotate via HIKVISION_PUSH_PASSWORD when possible.';
        }

        if ($approved === 0) {
            $steps[] = 'Configure the terminal PushSDK tab, confirm Registration Status = Online, then approve the pending device with a sector.';
        }

        if (($checks['migrations_applied'] ?? false) === false) {
            $steps[] = 'Run php artisan migrate --force inside the api container. The auto-updater normally does this automatically.';
        }

        if (($checks['routes_registered'] ?? false) === false) {
            $steps[] = 'Rebuild the route cache: php artisan optimize:clear && php artisan route:cache.';
        }

        if (($checks['schedule_registered'] ?? false) === false) {
            $steps[] = 'The hikvision:prune schedule is not registered; confirm routes/console.php was deployed and restart the scheduler container.';
        }

        if (($checks['attendance_repair_scheduled'] ?? false) === false) {
            $steps[] = 'The hikvision:repair-attendance-requests schedule is not registered; confirm routes/console.php was deployed and restart the scheduler container.';
        }

        if (($checks['access_events_received'] ?? false) === false) {
            $steps[] = 'No mapped access event yet: enable Platform Attendance on the terminal (local T&A disables it), enroll the employee locally with the exact Employee No., and punch once.';
        }

        return $steps;
    }
}
