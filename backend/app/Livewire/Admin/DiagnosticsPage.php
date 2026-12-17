<?php

namespace App\Livewire\Admin;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\AttendanceDevice;
use App\Models\AttendanceRequest;
use App\Models\ErpEmployee;
use App\Models\ZktecoAccessEvent;
use App\Models\ZktecoDeviceCommand;
use App\Models\ZktecoDeviceStatus;
use App\Models\ZktecoRawLog;
use App\Services\Diagnostics\LogTailReader;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Livewire\Component;

/**
 * Answers "why is attendance not arriving" from inside the app.
 *
 * Every question this page asks used to need a SQL client or shell access to a
 * Plesk box, which is exactly what the operator does not have during an
 * incident. The panels are deliberately ordered by the cause they rule out:
 * delivery first (did the request arrive at all), then ingestion (did it become
 * rows), then the log tail for everything neither of those explains.
 */
class DiagnosticsPage extends Component
{
    use InteractsWithAccessControl;

    public string $device_sn = '';

    /** Lookback window in hours, for every panel. */
    public int $hours = 24;

    public string $log_file = '';

    public string $log_level = '';

    public string $log_keyword = '';

    public int $log_lines = 300;

    public function mount(): void
    {
        $this->authorizePermission('admin.diagnostics.view');

        // Default to the first ZKTeco terminal so the page is useful on open
        // rather than an empty shell waiting for a serial to be typed.
        $this->device_sn = (string) (AttendanceDevice::query()
            ->where('device_type', 'zkteco')
            ->orderBy('id')
            ->value('device_identifier') ?? '');

        $this->log_file = (string) app(LogTailReader::class)->defaultFile();
    }

    public function setDevice(string $sn): void
    {
        $this->device_sn = $sn;
    }

    public function render()
    {
        $this->authorizePermission('admin.diagnostics.view');

        $window = max(1, min((int) $this->hours, 168));

        return view('livewire.admin.diagnostics-page', [
            'devices' => $this->devices(),
            'delivery' => $this->delivery($window),
            'outbox' => $this->outbox(),
            'ingestion' => $this->ingestion($window),
            'logs' => $this->logs(),
            'logFiles' => app(LogTailReader::class)->files(),
            // Named so the page can say "run migrations" instead of throwing:
            // the response columns ship with this same deploy.
            'responseColumnsAvailable' => Schema::hasColumn('zkteco_raw_logs', 'response_status'),
        ])->layout('layouts.app');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function devices(): array
    {
        $devices = AttendanceDevice::query()
            ->where('device_type', 'zkteco')
            ->orderBy('device_identifier')
            ->get(['id', 'device_identifier', 'device_sn', 'device_name', 'status', 'sector_id']);

        // new_attendance_devices has no last_seen_at column (only hikvision_devices does);
        // selecting one here 500s the page in production. Last-seen is derived from the
        // raw-log arrival time instead, matching ZktecoDevicePresence.
        $serials = $devices
            ->map(static fn (AttendanceDevice $device): string => trim((string) ($device->device_identifier ?: $device->device_sn)))
            ->filter(static fn (string $sn): bool => $sn !== '')
            ->unique()
            ->values();

        $lastSeenBySn = $serials->isEmpty()
            ? collect()
            : ZktecoRawLog::query()
                ->whereIn('device_sn', $serials->all())
                ->selectRaw('device_sn, max(created_at) as last_at')
                ->groupBy('device_sn')
                ->pluck('last_at', 'device_sn');

        return $devices->map(static function (AttendanceDevice $device) use ($lastSeenBySn): array {
            $sn = trim((string) ($device->device_identifier ?: $device->device_sn));
            $lastSeen = $lastSeenBySn->get($sn);

            return [
                'sn' => $sn,
                'name' => (string) ($device->device_name ?? ''),
                'status' => (string) ($device->status ?? ''),
                'last_seen' => $lastSeen ? Carbon::parse((string) $lastSeen)->format('Y-m-d H:i:s') : null,
            ];
        })->all();
    }

    /**
     * Did anything arrive, and what did we answer?
     *
     * `processed_at` is the cheapest existing signal for "arrived and produced
     * nothing": a raw rtlog row with a body and a null processed_at is an upload
     * that was acknowledged but yielded no events.
     *
     * @return array<string, mixed>
     */
    private function delivery(int $hours): array
    {
        $since = Carbon::now()->subHours($hours);

        if ($this->device_sn === '') {
            return ['empty' => true, 'reason' => 'No ZKTeco terminal is registered.'];
        }

        $endpoints = ZktecoRawLog::query()
            ->where('device_sn', $this->device_sn)
            ->where('created_at', '>=', $since)
            ->selectRaw('endpoint, method, count(*) as hits, max(created_at) as last_at')
            ->groupBy('endpoint', 'method')
            ->orderBy('last_at', 'desc')
            ->limit(20)
            ->get();

        $hasResponseColumns = Schema::hasColumn('zkteco_raw_logs', 'response_status');

        $columns = ['id', 'created_at', 'endpoint', 'method', 'raw_body', 'query_params', 'processed_at', 'body_purged_at'];
        if ($hasResponseColumns) {
            $columns[] = 'response_status';
            $columns[] = 'response_preview';
        }

        $rtlogRows = ZktecoRawLog::query()
            ->where('device_sn', $this->device_sn)
            ->whereIn('endpoint', ['/iclock/cdata', '/iclock/querydata', '/iclock/fdata'])
            ->where('created_at', '>=', $since)
            ->orderByDesc('id')
            ->limit(20)
            ->get($columns);

        $lastSeen = ZktecoRawLog::query()
            ->where('device_sn', $this->device_sn)
            ->max('created_at');

        $uploadEndpoints = $endpoints->filter(
            static fn ($row): bool => ! in_array($row->endpoint, ['/iclock/getrequest', '/iclock/getreq'], true)
        );

        return [
            'empty' => $endpoints->isEmpty(),
            'sn' => $this->device_sn,
            'last_seen' => $lastSeen ? (string) $lastSeen : null,
            'last_seen_ago' => $lastSeen ? Carbon::parse((string) $lastSeen)->diffInMinutes(Carbon::now()) : null,
            'endpoints' => $endpoints->map(static fn ($row): array => [
                'endpoint' => (string) $row->endpoint,
                'method' => (string) $row->method,
                'hits' => (int) $row->hits,
                'last_at' => (string) $row->last_at,
            ])->all(),
            'rows' => $this->uploadRows($rtlogRows),
            'upload_present' => $uploadEndpoints->isNotEmpty(),
            'response_columns' => $hasResponseColumns,
        ];
    }

    /**
     * The recent uploads, with the two facts that turn "no rows" into an answer:
     * which table the device says it sent, and the ACK we returned.
     *
     * A deterministic body that we answer with ERROR is a resend loop: the
     * terminal re-sends the identical bytes forever and every punch behind it
     * waits. Flagging repeats makes that visible without opening the DB.
     *
     * @param  Collection<int, ZktecoRawLog>  $rows
     * @return list<array<string, mixed>>
     */
    private function uploadRows(Collection $rows): array
    {
        $normalized = $rows->map(static function (ZktecoRawLog $row): array {
            $body = (string) ($row->raw_body ?? '');
            $query = is_array($row->query_params) ? $row->query_params : [];

            return [
                'id' => (int) $row->id,
                'at' => $row->created_at?->format('Y-m-d H:i:s'),
                'endpoint' => (string) $row->endpoint,
                'method' => (string) $row->method,
                'table' => (string) ($query['table'] ?? $query['tablename'] ?? '—'),
                'tablename' => (string) ($query['tablename'] ?? '—'),
                'bytes' => $row->raw_body === null ? null : strlen($body),
                'processed' => $row->processed_at !== null,
                'status' => $row->response_status ?? null,
                'ack' => $row->response_preview !== null ? trim((string) $row->response_preview) : null,
                'preview' => trim(preg_replace('/\s+/', ' ', mb_substr($body, 0, 300)) ?? ''),
                'repeating' => false,
            ];
        })->all();

        // "Repeating" is judged on the loaded window, which is enough: a loop
        // fires every few seconds, so the newest page is all identical rows.
        $counts = [];
        foreach ($normalized as $row) {
            $key = $row['endpoint'].'|'.$row['bytes'].'|'.$row['table'];
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        foreach ($normalized as $index => $row) {
            $key = $row['endpoint'].'|'.$row['bytes'].'|'.$row['table'];
            $normalized[$index]['repeating'] = $counts[$key] >= 3;
        }

        return $normalized;
    }

    /**
     * The ZKTeco command outbox for this terminal.
     *
     * A blocked upload queue means no command is ever delivered, so "did a
     * transaction query finally go out" is the direct evidence that the loop
     * cleared — and it is only visible here, not in the endpoint table.
     *
     * @return array<string, mixed>
     */
    private function outbox(): array
    {
        if ($this->device_sn === '') {
            return ['empty' => true];
        }

        $base = fn () => ZktecoDeviceCommand::query()->where('device_sn', $this->device_sn);

        $counts = $base()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        return [
            'empty' => $base()->count() === 0,
            'counts' => array_map('intval', $counts),
            'recent' => $base()
                ->orderByDesc('id')
                ->limit(10)
                ->get(['id', 'command_template', 'status', 'sent_at', 'acknowledged_at', 'created_at'])
                ->map(static fn (ZktecoDeviceCommand $command): array => [
                    'id' => (int) $command->id,
                    'type' => self::commandType((string) $command->command_template),
                    'status' => (string) $command->status,
                    'created_at' => $command->created_at?->format('Y-m-d H:i:s'),
                    'sent_at' => $command->sent_at?->format('Y-m-d H:i:s'),
                    'acked_at' => $command->acknowledged_at?->format('Y-m-d H:i:s'),
                ])
                ->all(),
        ];
    }

    private static function commandType(string $template): string
    {
        return match (true) {
            str_contains($template, 'tablename=transaction') => 'transaction query',
            str_contains($template, 'tablename=user') => 'user query',
            str_contains($template, 'DATA UPDATE user') => 'user write',
            str_contains($template, 'DATA DELETE') => 'user delete',
            str_contains($template, 'DATA UPDATE biophoto') => 'face push',
            str_contains($template, 'DATA UPDATE biodata') => 'fingerprint push',
            default => 'other',
        };
    }

    /**
     * Did what arrived become rows, and where could it have been dropped?
     *
     * @return array<string, mixed>
     */
    private function ingestion(int $hours): array
    {
        $since = Carbon::now()->subHours($hours);

        if ($this->device_sn === '') {
            return ['empty' => true];
        }

        $base = fn () => ZktecoAccessEvent::query()
            ->where('device_sn', $this->device_sn)
            ->where('created_at', '>=', $since);

        $events = $base()->count();

        $byCategory = $base()
            ->selectRaw('event_category, count(*) as total')
            ->groupBy('event_category')
            ->pluck('total', 'event_category')
            ->all();

        // A punch stamped ahead of the server is discarded by
        // isUnusableMachinePunchTime(), which looks identical to "nothing arrived".
        $future = $base()->where('event_time', '>', Carbon::now())->count();

        $pins = $base()
            ->whereNotNull('pin')
            ->where('pin', '>', 0)
            ->distinct()
            ->limit(500)
            ->pluck('pin')
            ->all();

        $known = $pins === []
            ? []
            : ErpEmployee::query()
                ->whereIn('erp_employee_id', array_map('intval', $pins))
                ->pluck('erp_employee_id')
                ->all();

        $knownSet = array_flip(array_map('intval', $known));
        $orphans = array_values(array_filter(
            array_map('intval', $pins),
            static fn (int $pin): bool => ! isset($knownSet[$pin])
        ));

        $requests = AttendanceRequest::query()
            ->where('created_at', '>=', $since)
            ->count();

        $deviceStatuses = ZktecoDeviceStatus::query()
            ->where('device_sn', $this->device_sn)
            ->where('created_at', '>=', $since)
            ->count();

        return [
            'empty' => false,
            'events' => $events,
            'by_category' => $byCategory,
            'future' => $future,
            'orphans' => count($orphans),
            'orphan_sample' => array_slice($orphans, 0, 15),
            'pins_seen' => count($pins),
            'requests' => $requests,
            'device_statuses' => $deviceStatuses,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function logs(): array
    {
        $reader = app(LogTailReader::class);

        $lines = $this->log_file === '' ? [] : $reader->tail($this->log_file);
        $filtered = $reader->filter($lines, $this->log_level, $this->log_keyword, max(1, min($this->log_lines, 1000)));

        $files = $reader->files();
        $modified = null;
        foreach ($files as $file) {
            if ($file['name'] === $this->log_file) {
                $modified = Carbon::createFromTimestamp($file['modified'])->format('Y-m-d H:i:s');
            }
        }

        return [
            'file' => $this->log_file,
            'file_modified' => $modified,
            'tail_lines' => count($lines),
            'shown' => count($filtered),
            'lines' => $filtered,
        ];
    }
}
