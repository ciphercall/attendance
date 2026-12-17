<?php

namespace App\Services\ZKTeco;

use App\Models\ZktecoAccessEvent;
use App\Services\AttendanceRequestWorkflowService;
use App\Models\ZktecoDeviceStatus;
use App\Models\ZktecoRawLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class ZktecoAnalyticsIngestionService
{
    public function __construct(
        private ZktecoEventTimeParser $eventTimeParser,
        private ZktecoReceiveTimeCorrector $receiveTimeCorrector,
    ) {}
    public function ingestRtlog(ZktecoRawLog $rawLog): int
    {
        return $this->ingestAccessEvents($rawLog, 'rtlog');
    }

    public function ingestTransactionQuery(ZktecoRawLog $rawLog): int
    {
        $queryParams = is_array($rawLog->query_params) ? $rawLog->query_params : [];
        $tableName = strtolower((string) ($queryParams['tablename'] ?? ''));

        if ($tableName !== 'transaction') {
            return 0;
        }

        return $this->ingestAccessEvents($rawLog, 'querydata');
    }

    public function ingestRtstate(ZktecoRawLog $rawLog): int
    {
        $deviceSn = trim((string) $rawLog->device_sn);
        $body = trim((string) $rawLog->raw_body);

        if ($deviceSn === '' || $body === '') {
            return 0;
        }

        $lines = preg_split('/\r?\n/', $body) ?: [];
        $timestamp = now()->toDateTimeString();
        $rows = [];

        foreach ($lines as $line) {
            $fields = $this->eventTimeParser->parseTabFields(trim((string) $line));
            if (empty($fields)) {
                continue;
            }

            $statusTime = $this->eventTimeParser->normalizeEventTime($fields['time'] ?? null, $rawLog->created_at);
            $sensor = (string) ($fields['sensor'] ?? '');
            $relay = (string) ($fields['relay'] ?? '');
            $alarm = (string) ($fields['alarm'] ?? '');
            $door = (string) ($fields['door'] ?? '');

            $rows[] = [
                'status_hash' => hash('sha256', implode('|', [$deviceSn, $statusTime, $sensor, $relay, $alarm, $door])),
                'raw_log_id' => $rawLog->id,
                'device_sn' => $deviceSn,
                'status_time' => $statusTime,
                'sensor' => $sensor,
                'relay' => $relay,
                'alarm' => $alarm,
                'door' => $door,
                'source' => 'rtstate',
                'payload' => json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'recorded_at' => optional($rawLog->created_at)->toDateTimeString(),
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
        }

        if (empty($rows)) {
            return 0;
        }

        $rows = collect($rows)->unique('status_hash')->values()->all();

        ZktecoDeviceStatus::query()->upsert(
            $rows,
            ['status_hash'],
            ['raw_log_id', 'status_time', 'sensor', 'relay', 'alarm', 'door', 'source', 'payload', 'recorded_at', 'updated_at']
        );

        return count($rows);
    }

    private function ingestAccessEvents(ZktecoRawLog $rawLog, string $source): int
    {
        $deviceSn = trim((string) $rawLog->device_sn);
        $body = trim((string) $rawLog->raw_body);

        if ($deviceSn === '' || $body === '') {
            return 0;
        }

        $lines = preg_split('/\r?\n/', $body) ?: [];
        $timestamp = now()->toDateTimeString();
        $parsed = [];

        foreach ($lines as $line) {
            $fields = $this->eventTimeParser->parseDeviceEventFields(trim((string) $line));
            if (empty($fields) || ! $this->looksLikeAccessEventFields($fields)) {
                continue;
            }

            $eventTime = $this->eventTimeParser->normalizeEventTimeStrict($fields['time'] ?? null);
            if ($eventTime === null) {
                Log::warning('ZKTeco: skipped access event without decodable device time', [
                    'raw_log_id' => $rawLog->id,
                    'device_sn' => $deviceSn,
                    'source' => $source,
                    'pin' => $fields['pin'] ?? null,
                ]);

                continue;
            }

            $parsed[] = [
                'fields' => $fields,
                'original_event_time' => $eventTime,
            ];
        }

        if ($parsed === []) {
            // An upload that arrives and yields nothing used to look exactly like
            // success: the ACK is 200, markProcessed is skipped and no line is
            // written. Recording the field names the parser actually saw is what
            // turns "attendance stopped" into a one-line answer.
            $firstLine = '';
            foreach ($lines as $line) {
                if (trim((string) $line) !== '') {
                    $firstLine = trim((string) $line);

                    break;
                }
            }

            Log::warning('zkteco.rtlog_parsed_zero', [
                'raw_log_id' => $rawLog->id,
                'device_sn' => $deviceSn,
                'source' => $source,
                'body_bytes' => strlen($body),
                'line_count' => count($lines),
                'field_names' => array_slice(
                    array_keys($this->eventTimeParser->parseDeviceEventFields($firstLine)),
                    0,
                    12
                ),
                'first_line_preview' => \App\Support\Diagnostics\SecretMasker::preview($firstLine, 160),
            ]);

            return 0;
        }

        $batchDelta = 0;
        if (config('zkteco.clamp_receive_time', true)) {
            $batchDelta = $this->receiveTimeCorrector->batchDayDelta(
                array_column($parsed, 'original_event_time'),
                $rawLog->created_at,
            );
        }

        $rows = [];
        foreach ($parsed as $item) {
            $fields = $item['fields'];
            $originalEventTime = $item['original_event_time'];
            $eventTime = $originalEventTime;
            $dayShifted = false;

            if (config('zkteco.clamp_receive_time', true)) {
                $correction = $this->receiveTimeCorrector->correctEventTime(
                    $originalEventTime,
                    $rawLog->created_at,
                    null,
                    $batchDelta >= 1 ? $batchDelta : null,
                );
                $eventTime = $correction['event_time'];
                $dayShifted = $correction['corrected'] && (int) ($correction['delta_days'] ?? 0) >= 1;
                if ($correction['corrected']) {
                    Log::warning('ZKTeco: clamped event_time to recorded_at day', [
                        'raw_log_id' => $rawLog->id,
                        'device_sn' => $deviceSn,
                        'source' => $source,
                        'pin' => $fields['pin'] ?? null,
                        'original_event_time' => $originalEventTime,
                        'corrected_event_time' => $eventTime,
                        'delta_days' => $correction['delta_days'],
                        'batch_delta_days' => $batchDelta,
                        'recorded_at' => optional($rawLog->created_at)->toDateTimeString(),
                    ]);
                }
            }

            $payloadFields = $fields;
            if ($dayShifted) {
                $payloadFields['device_time_raw'] = $originalEventTime;
            }
            $eventCode = (int) ($fields['event'] ?? 0);
            $pin = isset($fields['pin']) && is_numeric($fields['pin']) ? (int) $fields['pin'] : null;
            $verifyType = $this->normalizeVerifyType($fields, $eventCode);
            $doorNumber = isset($fields['eventaddr']) && is_numeric($fields['eventaddr'])
                ? (int) $fields['eventaddr']
                : 1;
            $inOutStatus = isset($fields['inoutstatus']) && is_numeric($fields['inoutstatus'])
                ? (int) $fields['inoutstatus']
                : 2;
            $eventIndex = isset($fields['index']) && is_numeric($fields['index'])
                ? (int) $fields['index']
                : null;
            $maskFlag = (string) ($fields['maskflag'] ?? '0');
            $temperature = isset($fields['temperature']) && is_numeric($fields['temperature'])
                ? round((float) $fields['temperature'], 2)
                : null;

            // Hash on pre-shift device time so repair day-shifts do not break re-ingest dedupe.
            $rows[] = [
                'event_hash' => $this->buildEventHash(
                    $deviceSn,
                    $originalEventTime,
                    $pin,
                    $eventCode,
                    $verifyType,
                    $eventIndex,
                    $doorNumber,
                    $inOutStatus,
                ),
                'raw_log_id' => $rawLog->id,
                'device_sn' => $deviceSn,
                'employee_id' => $pin ? $this->resolveEmployeeId($pin) : null,
                'pin' => $pin,
                'event_time' => $eventTime,
                'event_code' => $eventCode,
                'event_label' => $this->eventLabel($eventCode),
                'event_category' => $this->eventCategory($eventCode),
                'door_number' => $doorNumber,
                'in_out_status' => $inOutStatus,
                'in_out_label' => $this->inOutLabel($inOutStatus),
                'verify_type' => $verifyType,
                'verify_label' => $this->verifyLabel($verifyType),
                'event_index' => $eventIndex,
                'mask_detected' => $maskFlag === '1',
                'mask_flag' => $maskFlag,
                'temperature' => $temperature,
                'source' => $source,
                'payload' => json_encode($payloadFields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'recorded_at' => optional($rawLog->created_at)->toDateTimeString(),
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
        }

        if (empty($rows)) {
            return 0;
        }

        $rows = collect($rows)->unique('event_hash')->values()->all();

        ZktecoAccessEvent::query()->upsert(
            $rows,
            ['event_hash'],
            [
                'raw_log_id',
                'employee_id',
                'pin',
                'event_time',
                'event_code',
                'event_label',
                'event_category',
                'door_number',
                'in_out_status',
                'in_out_label',
                'verify_type',
                'verify_label',
                'event_index',
                'mask_detected',
                'mask_flag',
                'temperature',
                'source',
                'payload',
                'recorded_at',
                'updated_at',
            ]
        );

        $hashes = collect($rows)->pluck('event_hash')->filter()->values()->all();
        if ($hashes !== []) {
            $workflow = app(AttendanceRequestWorkflowService::class);
            $failed = 0;

            // One bad row must not fail the whole upload. The events are already
            // upserted above and the raw body is retained, so the attendance row
            // is a replayable projection — whereas a thrown exception here ends
            // the request in a 500 and the terminal re-sends the same batch
            // forever.
            ZktecoAccessEvent::query()
                ->whereIn('event_hash', $hashes)
                ->where('event_category', 'access')
                ->each(function (ZktecoAccessEvent $event) use ($workflow, &$failed, $rawLog): void {
                    try {
                        $workflow->recordFromAccessEvent($event);
                    } catch (\Throwable $e) {
                        $failed++;
                        Log::error('zkteco.attendance_write_failed', [
                            'raw_log_id' => $rawLog->id,
                            'device_sn' => $event->device_sn,
                            'event_hash' => $event->event_hash,
                            'pin' => $event->pin,
                            'event_code' => $event->event_code,
                            'event_time' => optional($event->event_time)->toDateTimeString(),
                            'error' => $e->getMessage(),
                        ]);
                    }
                });

            if ($failed > 0) {
                Log::warning('zkteco.attendance_write_summary', [
                    'raw_log_id' => $rawLog->id,
                    'device_sn' => $deviceSn,
                    'events' => count($hashes),
                    'failed' => $failed,
                    'note' => 'Events are stored; run zkteco:repair-attendance-requests to rebuild the day rows.',
                ]);
            }
        }

        return count($rows);
    }

    private function buildEventHash(
        string $deviceSn,
        string $hashEventTime,
        ?int $pin,
        int $eventCode,
        int|string $verifyType,
        ?int $eventIndex,
        int $doorNumber,
        int $inOutStatus,
    ): string {
        return hash('sha256', implode('|', [
            $deviceSn,
            $hashEventTime,
            (string) ($pin ?? 0),
            (string) $eventCode,
            (string) $verifyType,
            (string) ($eventIndex ?? ''),
            (string) $doorNumber,
            (string) $inOutStatus,
        ]));
    }

    private function resolveEmployeeId(int $pin): ?int
    {
        return $pin > 0 ? $pin : null;
    }

    private function looksLikeAccessEventFields(array $fields): bool
    {
        if (! isset($fields['pin']) || ! is_numeric((string) $fields['pin']) || (int) $fields['pin'] <= 0) {
            return false;
        }

        if (isset($fields['time']) && trim((string) $fields['time']) !== '') {
            return true;
        }

        if (isset($fields['time_second']) && is_numeric((string) $fields['time_second'])) {
            return true;
        }

        return false;
    }

    private function normalizeVerifyType(array $fields, int $eventCode): int
    {
        $raw = $fields['verifytype'] ?? $fields['verified'] ?? null;

        if ($raw !== null && $raw !== '' && is_numeric((string) $raw)) {
            return (int) $raw;
        }

        return match ($eventCode) {
            23, 26 => 1,
            default => 0,
        };
    }

    private function eventLabel(int $code): string
    {
        return match ($code) {
            0 => 'Normal Punch Open',
            1 => 'Punch During Normal Open Period',
            2 => 'First Card Normal Open',
            3 => 'Multi-Card Open',
            4 => 'Emergency Password Open',
            5 => 'Door Open During Normal Open Period',
            8 => 'Remote Open',
            9 => 'Remote Close',
            23 => 'Press Fingerprint Open',
            26 => 'Card + Fingerprint Open',
            50 => 'Threat Alarm',
            51 => 'Entry Keypad Tamper Alarm',
            52 => 'Host Unit Tamper Alarm',
            53 => 'Verify Failed Alarm',
            54 => 'Forced Lock Alarm',
            55 => 'Anti-Passback Alarm',
            100 => 'Door Open',
            101 => 'Door Close',
            102 => 'Door Close (Timeout)',
            103 => 'Door Forced Open',
            104 => 'Door Held Too Long',
            200 => 'Normal Open Time Start',
            201 => 'Normal Open Time End',
            206 => 'Door Opened Correctly',
            220 => 'Auxiliary Output Open',
            221 => 'Auxiliary Output Close',
            default => "Unknown ({$code})",
        };
    }

    private function eventCategory(int $code): string
    {
        if ($code >= 0 && $code <= 49) {
            return 'access';
        }

        if ($code >= 50 && $code <= 99) {
            return 'alarm';
        }

        if ($code >= 100 && $code <= 199) {
            return 'door';
        }

        if ($code >= 200 && $code <= 255) {
            return 'system';
        }

        return 'other';
    }

    private function verifyLabel(int $type): string
    {
        return match ($type) {
            0 => 'Password',
            1 => 'Fingerprint',
            2 => 'Card',
            15 => 'Face',
            200 => 'System',
            default => 'Other',
        };
    }

    private function inOutLabel(int $status): string
    {
        return match ($status) {
            0 => 'entry',
            1 => 'exit',
            default => 'n/a',
        };
    }
}