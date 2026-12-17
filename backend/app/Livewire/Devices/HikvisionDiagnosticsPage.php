<?php

namespace App\Livewire\Devices;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\HikvisionAccessEvent;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;
use App\Models\HikvisionRawLog;
use App\Services\Hikvision\HikvisionEventIngestionService;
use App\Services\Hikvision\HikvisionPayloadDecoder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Component;

class HikvisionDiagnosticsPage extends Component
{
    use InteractsWithAccessControl;

    public bool $confirmFix = false;

    public string $statusMessage = '';

    /**
     * Command results panel: the raw log only records request types, so the
     * outcome of one command (which code the terminal returned) was invisible
     * without a shell. An empty filter lists the most recent commands.
     */
    public string $commandEmployee = '';

    public string $errorMessage = '';

    public string $actionOutput = '';

    public ?int $inspectRawLogId = null;

    public string $endpointFilter = '';

    public string $pullMessage = '';

    /**
     * @var array<string, mixed>|null
     */
    private ?array $inspection = null;

    public function mount(): void
    {
        $this->authorizePermission('attendance.devices.view');
    }

    public function applyFix(): void
    {
        $this->authorizePermission('attendance.devices.view');

        if (! $this->confirmFix) {
            $this->errorMessage = 'Tick the confirmation box before applying the fix.';

            return;
        }

        $this->statusMessage = '';
        $this->errorMessage = '';
        $this->actionOutput = '';

        $output = [];

        try {
            try {
                $exit = Artisan::call('config:clear');
                $output[] = 'Config clear (exit '.$exit.'): '.trim(Artisan::output());
            } catch (\Throwable $e) {
                $output[] = 'Config clear failed: '.$e->getMessage();
            }

            if (function_exists('opcache_reset')) {
                try {
                    opcache_reset();
                    $output[] = 'OPcache reset.';
                } catch (\Throwable $e) {
                    $output[] = 'OPcache reset failed: '.$e->getMessage();
                }
            }

            $fileConfig = require config_path('hikvision.php');
            $password = (string) ($fileConfig['auth']['default_password'] ?? 'HikPushKey2026');
            $username = (string) ($fileConfig['auth']['username'] ?? 'admin');

            if ($password === '') {
                throw new \RuntimeException('The config file has no PushSDK password.');
            }

            $count = 0;

            HikvisionDevice::query()->chunkById(100, function ($devices) use ($password, $username, &$count): void {
                foreach ($devices as $device) {
                    $device->push_username = $username;
                    $device->push_password = $password;
                    $device->auth_challenge = null;
                    $device->auth_challenge_at = null;
                    $device->login_attempts = 0;
                    $device->locked_until = null;
                    $device->save();
                    $count++;
                }
            });

            $output[] = "Credentials reset for {$count} device(s).";

            Log::info('Hikvision PushSDK fix applied from diagnostics panel', [
                'user_id' => auth()->id(),
                'devices' => $count,
            ]);

            $this->actionOutput = implode("\n", $output);
            $this->statusMessage = 'PushSDK fix applied. Wait a few seconds, then set the terminal Password and click Save/Refresh.';
        } catch (\Throwable $e) {
            report($e);
            $this->actionOutput = implode("\n", $output);
            $this->errorMessage = 'Fix failed: '.$e->getMessage();
        }
    }

    public function inspect(int $rawLogId): void
    {
        $this->authorizePermission('attendance.devices.view');

        $this->inspectRawLogId = $rawLogId;
        $this->inspection = null;
    }

    public function closeInspector(): void
    {
        $this->inspectRawLogId = null;
        $this->inspection = null;
    }

    public function setEndpointFilter(string $endpoint): void
    {
        $this->authorizePermission('attendance.devices.view');

        $this->endpointFilter = $endpoint;
    }

    /**
     * Queue an access-event pull for one device. This is the path that works even
     * when push is broken, so it is the operator's first recovery action.
     */
    public function pullEvents(int $deviceId): void
    {
        $this->authorizePermission('attendance.devices.view');

        $this->pullMessage = '';

        try {
            $exit = Artisan::call('hikvision:pull-events', ['--device' => (string) $deviceId]);
            $output = trim(Artisan::output());

            $this->pullMessage = $exit === 0
                ? ($output !== '' ? $output : 'Pull queued.')
                : 'Pull failed: '.$output;
        } catch (\Throwable $e) {
            report($e);
            $this->pullMessage = 'Pull failed: '.$e->getMessage();
        }
    }

    /**
     * Decrypts and decodes the inspected request exactly once per render, then
     * exposes the body, the decoded event items and the ingestion verdicts.
     *
     * @return array{
     *     log: HikvisionRawLog|null,
     *     body: array{available: bool, state: string, state_label: string, format: string, json: string|null, error: string|null},
     *     items: array<int, array<string, mixed>>,
     *     verdicts: array<int, array<string, mixed>>
     * }
     */
    public function inspection(): array
    {
        if ($this->inspection !== null) {
            return $this->inspection;
        }

        $emptyBody = [
            'available' => false,
            'state' => 'missing',
            'state_label' => 'No raw body',
            'format' => 'none',
            'json' => null,
            'error' => null,
        ];

        $result = ['log' => null, 'body' => $emptyBody, 'items' => [], 'verdicts' => []];

        if ($this->inspectRawLogId === null) {
            return $this->inspection = $result;
        }

        $log = HikvisionRawLog::query()->find($this->inspectRawLogId);
        if ($log === null) {
            return $this->inspection = $result;
        }

        $result['log'] = $log;
        $result['body'] = $this->resolveBody($log);

        if (! $result['body']['available']) {
            return $this->inspection = $result;
        }

        $rawItems = $this->resolveRawItems($this->plainBody($log));
        $result['items'] = array_map(
            fn (array $item): array => $this->describeItem($item),
            $rawItems
        );

        $device = blank($log->device_id)
            ? null
            : HikvisionDevice::query()->where('device_id', $log->device_id)->first();

        if ($device !== null && $rawItems !== []) {
            $result['verdicts'] = app(HikvisionEventIngestionService::class)->explainEventItems($device, $rawItems);
        }

        return $this->inspection = $result;
    }

    /**
     * @return array{available: bool, state: string, state_label: string, format: string, json: string|null, error: string|null}
     */
    private function resolveBody(HikvisionRawLog $log): array
    {
        $raw = $this->plainBody($log);

        if ($raw === null) {
            $purged = $log->body_purged_at !== null;

            return [
                'available' => false,
                'state' => $purged ? 'purged' : 'empty',
                'state_label' => $purged ? 'Purged after ingest' : 'Request had no body',
                'format' => 'none',
                'json' => null,
                'error' => null,
            ];
        }

        return [
            'available' => true,
            'state' => 'captured',
            'state_label' => 'Captured body',
            'format' => $this->detectFormat($raw),
            'json' => $this->prettyPrint($raw),
            'error' => null,
        ];
    }

    private function plainBody(HikvisionRawLog $log): ?string
    {
        $raw = (string) ($log->payload ?? '');

        if ($raw === '') {
            return null;
        }

        if (! $log->payload_encrypted) {
            return $raw;
        }

        try {
            return Crypt::decryptString($raw);
        } catch (\Throwable $e) {
            Log::warning('hikvision.diagnostics_decrypt_failed', [
                'raw_log_id' => $log->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Raw eventList items, unchanged, so they can be handed to the ingestion service.
     *
     * @return array<int, array<string, mixed>>
     */
    private function resolveRawItems(?string $raw): array
    {
        if ($raw === null) {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || ! is_array($decoded['eventList'] ?? null)) {
            return [];
        }

        return array_values(array_filter($decoded['eventList'], 'is_array'));
    }

    /**
     * View-facing description of one raw item, including its decoded payload.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function describeItem(array $item): array
    {
        $payload = app(HikvisionPayloadDecoder::class)->decodeData(
            isset($item['dataFormat']) ? (string) $item['dataFormat'] : null,
            isset($item['data']) ? (string) $item['data'] : ''
        );

        return [
            'uuid' => (string) ($item['UUID'] ?? ''),
            'data_format' => (string) ($item['dataFormat'] ?? ''),
            'data_bytes' => strlen((string) ($item['data'] ?? '')),
            'decoded' => $payload,
            'decoded_json' => $payload === null
                ? null
                : json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
    }

    private function detectFormat(string $raw): string
    {
        $trimmed = ltrim($raw);

        if ($trimmed === '') {
            return 'empty';
        }

        $first = $trimmed[0];

        if ($first === '{' || $first === '[') {
            return 'json';
        }

        if ($first === '<') {
            return 'xml';
        }

        return 'binary';
    }

    private function prettyPrint(string $raw): string
    {
        $decoded = json_decode($raw, true);

        if (is_array($decoded)) {
            $pretty = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            return $pretty === false ? $raw : $pretty;
        }

        return $raw;
    }

    public function render()
    {
        $fileConfig = require config_path('hikvision.php');
        $fileKey = (string) ($fileConfig['auth']['password'] ?? '');
        $commissioningKey = (string) ($fileConfig['auth']['default_password'] ?? 'HikPushKey2026');
        $fileUsername = (string) ($fileConfig['auth']['username'] ?? 'admin');
        $runtimeKey = (string) config('hikvision.auth.password', '');
        $runtimeUsername = (string) config('hikvision.auth.username', 'admin');

        $migrations = Schema::hasTable('migrations')
            ? DB::table('migrations')->where('migration', 'like', '2026_11_11_%')->orderBy('id')->get()
            : collect();

        $migrationNames = [
            '2026_11_11_000001_create_hikvision_tables',
            '2026_11_11_000002_create_device_sync_tables',
            '2026_11_11_000003_reset_hikvision_push_credentials',
            '2026_11_11_000004_set_hikvision_push_password',
            '2026_11_11_000005_force_hikvision_push_password',
        ];
        $ranMigrations = $migrations->pluck('migration')->all();
        $migrationChecks = collect($migrationNames)->map(fn (string $name) => [
            'name' => $name,
            'ran' => in_array($name, $ranMigrations, true),
        ]);

        $devices = Schema::hasTable('hikvision_devices')
            ? HikvisionDevice::query()->withCount('users')->with('attendanceDevice')->orderByDesc('id')->limit(20)->get()
            : collect();

        $rawLogs = Schema::hasTable('hikvision_raw_logs')
            ? HikvisionRawLog::query()
                ->when($this->endpointFilter !== '', fn ($query) => $query->where('endpoint', $this->endpointFilter))
                ->latest('id')
                ->limit(50)
                ->get([
                    'id',
                    'endpoint',
                    'device_id',
                    'headers',
                    'payload_size',
                    'payload',
                    'payload_encrypted',
                    'body_purged_at',
                    'response_status',
                    'created_at',
                    'processed_at',
                ])
            : collect();

        $endpointOptions = Schema::hasTable('hikvision_raw_logs')
            ? HikvisionRawLog::query()
                ->select('endpoint')
                ->distinct()
                ->orderBy('endpoint')
                ->pluck('endpoint')
                ->all()
            : [];

        $recentEvents = Schema::hasTable('hikvision_access_events')
            ? HikvisionAccessEvent::query()->latest('event_time')->limit(10)->get([
                'raw_log_id',
                'event_time',
                'device_id',
                'employee_no',
                'employee_id',
                'mapping_source',
                'event_category',
                'major_type',
                'minor_type',
                'in_out_status',
                'skip_reason',
            ])
            : collect();

        $skippedByReason = Schema::hasTable('hikvision_access_events')
            ? HikvisionAccessEvent::query()
                ->where('created_at', '>=', now()->subDay())
                ->whereNotNull('skip_reason')
                ->selectRaw('skip_reason, count(*) as aggregate')
                ->groupBy('skip_reason')
                ->orderByDesc('aggregate')
                ->pluck('aggregate', 'skip_reason')
                ->all()
            : [];

        $rawLogCount = Schema::hasTable('hikvision_raw_logs')
            ? HikvisionRawLog::query()->where('created_at', '>=', now()->subDay())->count()
            : 0;
        $eventCount = Schema::hasTable('hikvision_access_events')
            ? HikvisionAccessEvent::query()->where('created_at', '>=', now()->subDay())->count()
            : 0;
        $pendingCommands = Schema::hasTable('hikvision_device_commands')
            ? HikvisionDeviceCommand::query()->whereIn('status', ['pending', 'sent'])->count()
            : 0;
        $failedCommands = Schema::hasTable('hikvision_device_commands')
            ? HikvisionDeviceCommand::query()->where('status', 'failed')->count()
            : 0;

        $checks = [
            'Feature enabled' => (bool) config('hikvision.enabled', true),
            'PushSDK tables' => Schema::hasTable('hikvision_devices')
                && Schema::hasTable('hikvision_raw_logs')
                && Schema::hasTable('hikvision_device_users')
                && Schema::hasTable('hikvision_access_events')
                && Schema::hasTable('hikvision_device_commands')
                && Schema::hasTable('device_user_templates')
                && Schema::hasTable('device_user_sync_states'),
            'PushSDK routes' => Route::has('hikvision.push.auth-info')
                && Route::has('hikvision.push.login')
                && Route::has('hikvision.push.command-request')
                && Route::has('hikvision.push.event'),
            'Runtime key configured' => $runtimeKey !== '',
            'Device rows use the code default key' => $devices->isNotEmpty()
                && $devices->every(fn ($device) => hash_equals($commissioningKey, (string) $device->push_password)),
        ];

        $ready = ! in_array(false, $checks, true);

        $keyPreview = $runtimeKey === '' ? 'not configured' : substr($runtimeKey, 0, 4).'...'.substr($runtimeKey, -4);
        $fileKeyPreview = $fileKey === '' ? 'not configured' : substr($fileKey, 0, 4).'...'.substr($fileKey, -4);

        // What the terminal actually answered per command. `status` alone is the
        // HTTP-ish result the device reported; `result_code`/`result_message`
        // carry the firmware's own verdict and are what distinguish "accepted"
        // from "rejected but answered 200".
        $commandRows = Schema::hasTable('hikvision_device_commands')
            ? HikvisionDeviceCommand::query()
                ->when(trim($this->commandEmployee) !== '', fn ($query) => $query
                    ->where('employee_no', 'like', '%'.trim($this->commandEmployee).'%'))
                ->orderByDesc('id')
                ->limit(30)
                ->get()
                ->map(static fn (HikvisionDeviceCommand $command): array => [
                    'type' => (string) ($command->command_type ?? '—'),
                    'device' => (string) ($command->device_id ?? '—'),
                    'employee' => (string) ($command->employee_no ?? '—'),
                    'status' => (string) ($command->status ?? '—'),
                    'result_status' => $command->result_status,
                    'result_code' => (string) ($command->result_code ?? '—'),
                    'result_message' => (string) ($command->result_message ?? ''),
                    'error' => (string) ($command->error ?? ''),
                    'result_data' => mb_substr((string) ($command->result_data ?? ''), 0, 240),
                    'updated' => $command->updated_at?->format('Y-m-d H:i:s') ?? '—',
                ])->all()
            : [];

        return view('livewire.devices.hikvision-diagnostics-page', [
            'checks' => $checks,
            'ready' => $ready,
            'migrations' => $migrations,
            'migrationChecks' => $migrationChecks,
            'devices' => $devices,
            'recentEvents' => $recentEvents,
            'skippedByReason' => $skippedByReason,
            'rawLogs' => $rawLogs,
            'rawLogCount' => $rawLogCount,
            'eventCount' => $eventCount,
            'pendingCommands' => $pendingCommands,
            'failedCommands' => $failedCommands,
            'keyPreview' => $keyPreview,
            'fileKeyPreview' => $fileKeyPreview,
            'keyMatches' => $runtimeKey !== '' && $runtimeKey === $fileKey,
            'keySource' => (string) config('hikvision.auth.password_source', 'config'),
            'runtimeUsername' => $runtimeUsername,
            'fileUsername' => $fileUsername,
            'appUrl' => (string) config('app.url'),
            'pushPath' => trim((string) config('hikvision.prefix', 'iot'), '/').'/{DEVID}/global/0-global/model/service/operate/PUSH',
            'inspection' => $this->inspection(),
            'endpointOptions' => $endpointOptions,
            'endpointFilter' => $this->endpointFilter,
            'commandRows' => $commandRows,
            'commandEmployee' => $this->commandEmployee,
            'pullMessage' => $this->pullMessage,
        ])->layout('layouts.app');
    }
}
