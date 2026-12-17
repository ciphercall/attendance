<?php

namespace App\Services\Hikvision;

use App\Models\HikvisionRawLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

class HikvisionRawLogService
{
    public function record(Request $request, string $endpoint, ?string $deviceId, bool $force = false): ?HikvisionRawLog
    {
        // Heartbeat-style operations (CommandRequest every commandInterval) would
        // otherwise write a row per poll: ~17k/day per device at 5s, far more when
        // the terminal is re-authenticating. Liveness is already tracked by
        // hikvision_devices.last_seen_at, so these are skipped by default.
        // A rejection is always recorded: that is the signal worth keeping.
        if (! $force && $this->isSkipped($endpoint)) {
            return null;
        }

        $raw = $request->getContent();
        $size = strlen($raw);
        $payload = $raw !== '' ? $raw : null;
        $encrypted = false;

        if ($payload !== null && config('hikvision.raw_logs.encrypt', true)) {
            try {
                $payload = Crypt::encryptString($payload);
                $encrypted = true;
            } catch (\Throwable $e) {
                Log::warning('hikvision.raw_log_encrypt_failed', ['error' => $e->getMessage()]);
            }
        }

        try {
            return HikvisionRawLog::query()->create([
                'endpoint' => $endpoint,
                'http_method' => $request->getMethod(),
                'device_id' => $deviceId,
                'ip' => $request->ip(),
                'headers' => $this->redactHeaders($request->headers->all()),
                'payload' => $payload,
                'payload_encrypted' => $encrypted,
                'payload_size' => $size,
            ]);
        } catch (\Throwable $e) {
            // Raw capture must never make the device endpoint fail.
            Log::error('hikvision.raw_log_failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    public function markProcessed(?HikvisionRawLog $log, ?int $responseStatus = null): void
    {
        if ($log === null) {
            return;
        }

        $log->processed_at = now();

        if ($responseStatus !== null) {
            $log->response_status = $responseStatus;
        }

        if (config('hikvision.raw_logs.purge_after_ingest', true)) {
            $log->payload = null;
            $log->body_purged_at = now();
        }

        $log->save();
    }

    /**
     * @param  array<string, array<int, string|null>>  $headers
     * @return array<string, array<int, string|null>>
     */
    private function redactHeaders(array $headers): array
    {
        foreach (['authorization', 'my-custom-auth', 'cookie', 'x-csrf-token'] as $key) {
            if (array_key_exists($key, $headers)) {
                $headers[$key] = ['[redacted]'];
            }
        }

        return $headers;
    }

    /**
     * CommandRequest is a bodyless heartbeat sent every commandInterval: at 5s that
     * is ~17k rows/day per device, and it buries real Event traffic in the panel.
     * Liveness is already tracked by hikvision_devices.last_seen_at.
     *
     * AuthInfo/Login are deliberately NOT skipped: a healthy terminal re-authenticates
     * rarely, so their presence at high frequency is the signal that the challenge
     * chain is broken. Hiding them would hide the symptom.
     */
    private function isSkipped(string $endpoint): bool
    {
        $skipped = (array) config('hikvision.raw_logs.skip_endpoints', ['CommandRequest']);

        return in_array($endpoint, $skipped, true);
    }
}
