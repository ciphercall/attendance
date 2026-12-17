<?php

namespace App\Services\ZKTeco;

use App\Models\ZktecoRawLog;
use App\Services\AttendanceDeviceRegistryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class ZktecoRawLogLifecycleService
{
    public const TIER_HEARTBEAT = 'heartbeat';

    public const TIER_SLIM = 'slim';

    public const TIER_FULL = 'full';

    public function __construct(
        private AttendanceDeviceRegistryService $deviceRegistryService
    ) {}

    public function record(Request $request, string $endpoint): ZktecoRawLog
    {
        $tier = $this->resolveTier($request, $endpoint);
        $deviceSn = $this->resolveDeviceSn($request);
        $body = $request->getContent();
        $storeHeaders = (bool) config('zkteco.raw_log.store_headers', false);

        $attributes = [
            'device_sn' => $deviceSn,
            'endpoint' => $endpoint,
            'method' => strtoupper($request->method()),
            'log_tier' => $tier,
            'ip' => $request->ip(),
            'user_agent' => $tier === self::TIER_HEARTBEAT ? null : $request->userAgent(),
            'content_type' => $tier === self::TIER_HEARTBEAT ? null : $request->header('Content-Type'),
            'query_params' => $this->resolveQueryParams($request, $tier),
            'form_params' => $tier === self::TIER_FULL ? $request->request->all() : null,
            'headers' => $storeHeaders && $tier === self::TIER_FULL ? $request->headers->all() : null,
            'raw_body' => $this->shouldStoreBody($tier, $body) ? $body : null,
        ];

        $record = ZktecoRawLog::create($attributes);

        // Lets the response logger close the row without every handler having to
        // return the model to a wrapper: eleven handlers, one hook.
        $request->attributes->set('zkteco_raw_log_id', $record->id);

        if ($deviceSn !== null && trim($deviceSn) !== '') {
            $queryParams = is_array($record->query_params) ? $record->query_params : [];

            // Registration is a side effect of logging, and it runs before any
            // handler. If it throws, the request 500s and the terminal retries
            // the same body forever — so a registry failure must never be able
            // to fail an upload.
            try {
                $this->deviceRegistryService->registerZktecoDevice($deviceSn, [
                    'ipAddress' => $record->ip,
                    'model' => $queryParams['DeviceType'] ?? null,
                    'lastSyncAt' => $record->created_at,
                ]);
            } catch (Throwable $e) {
                Log::error('zkteco.device_registration_failed', [
                    'device_sn' => $deviceSn,
                    'raw_log_id' => $record->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $record;
    }

    public function markProcessed(ZktecoRawLog $rawLog): void
    {
        if (! (bool) config('zkteco.raw_log.purge_body_after_ingest', true)) {
            return;
        }

        if ($rawLog->body_purged_at !== null && $rawLog->raw_body === null) {
            return;
        }

        $timestamp = now();

        $rawLog->forceFill([
            'processed_at' => $rawLog->processed_at ?? $timestamp,
            'raw_body' => null,
            'headers' => null,
            'form_params' => null,
            'body_purged_at' => $timestamp,
        ])->save();
    }

    /**
     * Null leftover querydata bodies for one device dump (all packets, not only packidx=last).
     */
    public function purgeQuerydataDump(string $deviceSn, ?int $cmdId = null): int
    {
        if (! (bool) config('zkteco.raw_log.purge_body_after_ingest', true) || trim($deviceSn) === '') {
            return 0;
        }

        $query = $this->leftoverBodyQuery()
            ->where('endpoint', '/iclock/querydata')
            ->where('device_sn', $deviceSn);

        if ($cmdId !== null && $cmdId > 0) {
            $cmd = (string) $cmdId;
            $query->where(function ($inner) use ($cmd, $cmdId) {
                $inner->where('query_params->cmdid', $cmd)
                    ->orWhere('query_params->cmdid', $cmdId);
            });
        } else {
            $query->where('created_at', '>=', now()->subMinutes(30));
        }

        $purged = 0;
        $query->orderBy('id')->chunkById(500, function ($rows) use (&$purged) {
            foreach ($rows as $row) {
                $this->markProcessed($row);
                $purged++;
            }
        });

        return $purged;
    }

    /**
     * Backfill: drop stored bodies only after ingest created access events or the row is processed.
     */
    public function leftoverBodyQuery(): Builder
    {
        return ZktecoRawLog::query()
            ->whereNotNull('raw_body')
            ->where(function ($query) {
                $query->whereNotNull('processed_at')
                    ->orWhereExists(function ($sub) {
                        $sub->selectRaw('1')
                            ->from('zkteco_access_events')
                            ->whereColumn('zkteco_access_events.raw_log_id', 'zkteco_raw_logs.id');
                    });
            });
    }

    /**
     * Daily prune: any leftover stored body after backfill + repair (includes unparsed packets).
     */
    public function remainingBodyQuery(): Builder
    {
        return ZktecoRawLog::query()->whereNotNull('raw_body');
    }

    private function resolveTier(Request $request, string $endpoint): string
    {
        $method = strtoupper($request->method());
        $heartbeatMode = (string) config('zkteco.raw_log.heartbeat_mode', 'slim');

        if ($heartbeatMode === 'slim' && $method === 'GET' && in_array($endpoint, [
            '/iclock/ping',
            '/iclock/getrequest',
            '/iclock/service/control',
        ], true)) {
            return self::TIER_HEARTBEAT;
        }

        if ($method === 'GET' && $endpoint === '/iclock/cdata') {
            return self::TIER_SLIM;
        }

        if (in_array($endpoint, [
            '/iclock/registry',
            '/iclock/push',
            '/iclock/devicecmd',
            '/iclock/fdata',
            '/iclock/exchange',
        ], true) && trim($request->getContent()) === '') {
            return self::TIER_SLIM;
        }

        return self::TIER_FULL;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveQueryParams(Request $request, string $tier): ?array
    {
        if ($tier === self::TIER_HEARTBEAT) {
            $sn = $this->resolveDeviceSn($request);

            return $sn !== null ? ['SN' => $sn] : $request->query();
        }

        return $request->query();
    }

    private function shouldStoreBody(string $tier, string $body): bool
    {
        if ($tier !== self::TIER_FULL) {
            return false;
        }

        return $body !== '';
    }

    private function resolveDeviceSn(Request $request): ?string
    {
        $deviceSn = $request->query('SN')
            ?? $request->input('SN')
            ?? $request->query('sn')
            ?? $request->input('sn');

        return $deviceSn ? (string) $deviceSn : null;
    }
}
