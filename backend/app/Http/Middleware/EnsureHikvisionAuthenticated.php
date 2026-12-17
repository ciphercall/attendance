<?php

namespace App\Http\Middleware;

use App\Models\HikvisionDevice;
use App\Services\Hikvision\HikvisionCrypto;
use App\Services\Hikvision\HikvisionProtocolAuthenticator;
use App\Services\Hikvision\HikvisionRawLogService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\IpUtils;

class EnsureHikvisionAuthenticated
{
    public function __construct(
        private HikvisionProtocolAuthenticator $authenticator,
        private HikvisionCrypto $crypto,
        private HikvisionRawLogService $rawLogs,
    ) {}

    public function handle(Request $request, Closure $next): Response|JsonResponse
    {
        $block = $this->blockReason($request);
        if ($block !== null) {
            return $this->encrypted($request, null, [
                'status' => $block['status'],
                'code' => $block['code'],
                'errorMsg' => $block['message'],
            ], $block['status']);
        }

        $deviceId = (string) $request->route('devid');
        $device = HikvisionDevice::query()->where('device_id', $deviceId)->first();

        if ($device === null) {
            return $this->json([
                'status' => 401,
                'code' => '0x0020000f',
                'errorMsg' => 'Device is not registered.',
            ], 401);
        }

        if ($this->authenticator->locked($device)) {
            return $this->encrypted($request, $device, [
                'status' => 401,
                'code' => '0x00200010',
                'errorMsg' => 'Device is locked. Try again later.',
            ], 401);
        }

        if ($this->authenticator->authDisabled($device)) {
            $nextChallenge = $this->authenticator->issueChallenge($device);
            $request->attributes->set('hikvision_device', $device);
            $request->attributes->set('hikvision_next_challenge', $nextChallenge);

            return $this->finish($request, $device, $next($request), $nextChallenge);
        }

        $nextChallenge = $this->authenticator->consumeChallenge($device, $request->header('My-Custom-Auth'));

        if ($nextChallenge === null) {
            // A rejected device request must leave a trace: without this row a
            // 401'd Event is indistinguishable from an Event that never arrived.
            $this->recordRejection($request, $deviceId, 'invalid_challenge');

            return $this->encrypted($request, $device, [
                'status' => 401,
                'code' => '0x0020000f',
                'errorMsg' => 'Invalid SessionID.',
            ], 401);
        }

        $request->attributes->set('hikvision_device', $device);
        $request->attributes->set('hikvision_next_challenge', $nextChallenge);

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            report($e);
            $response = $this->encrypted($request, $device, [
                'status' => 500,
                'code' => '0x0020000e',
                'errorMsg' => 'Internal error.',
            ], 500);
        }

        return $this->finish($request, $device, $response, $nextChallenge);
    }

    private function finish(Request $request, HikvisionDevice $device, Response|JsonResponse $response, string $challenge): Response|JsonResponse
    {
        $response->headers->set('My-Custom-Challenge', $challenge);

        return $response;
    }

    /**
     * Persist a rejected device request so it is visible in the diagnostics panel.
     * Best effort: a logging failure must never change the protocol response.
     */
    private function recordRejection(Request $request, string $deviceId, string $reason): void
    {
        try {
            $endpoint = basename((string) $request->path());
            $log = $this->rawLogs->record($request, $endpoint !== '' ? $endpoint : 'Unknown', $deviceId, true);

            if ($log !== null) {
                $this->rawLogs->markProcessed($log, 401);
            }

            Log::warning('hikvision.request_rejected', [
                'reason' => $reason,
                'device_id' => $deviceId,
                'endpoint' => $endpoint,
                'ip' => $request->ip(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function encrypted(Request $request, ?HikvisionDevice $device, array $payload, int $status): Response|JsonResponse
    {
        if ($device === null) {
            return $this->json($payload, $status);
        }

        $material = $this->crypto->requestKeyMaterial($request);
        if ($material === null) {
            if ($request->query('security') !== null) {
                return $this->json([
                    'status' => 400,
                    'code' => '0x0020000e',
                    'errorMsg' => 'Invalid encryption parameters.',
                ], 400);
            }

            return $this->json($payload, $status);
        }

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $ciphertext = $json === false ? null : $this->crypto->encryptPayload($json, $device, $material);

        if ($ciphertext === null) {
            return $this->json([
                'status' => 500,
                'code' => '0x0020000e',
                'errorMsg' => 'Encryption failed.',
            ], 500);
        }

        return response($ciphertext, $status, ['Content-Type' => 'application/octet-stream']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status);
    }

    /**
     * @return array{status: int, code: string, message: string}|null
     */
    private function blockReason(Request $request): ?array
    {
        $max = (int) config('hikvision.security.max_payload_bytes', 8388608);
        if ($max > 0 && strlen($request->getContent()) > $max) {
            return ['status' => 413, 'code' => '0x0020000a', 'message' => 'Payload too large.'];
        }

        $allowed = (array) config('hikvision.security.allowed_ips', []);
        if ($allowed === []) {
            return null;
        }

        if (! IpUtils::checkIp((string) $request->ip(), $allowed)) {
            return ['status' => 403, 'code' => '0x0020000a', 'message' => 'Forbidden.'];
        }

        return null;
    }
}
