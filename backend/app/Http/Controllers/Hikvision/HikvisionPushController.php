<?php

namespace App\Http\Controllers\Hikvision;

use App\Http\Controllers\Controller;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;
use App\Services\Hikvision\HikvisionCommandQueue;
use App\Services\Hikvision\HikvisionCrypto;
use App\Services\Hikvision\HikvisionDeviceRegistryService;
use App\Services\Hikvision\HikvisionEventIngestionService;
use App\Services\Hikvision\HikvisionPayloadDecoder;
use App\Services\Hikvision\HikvisionPersonIngestionService;
use App\Services\Hikvision\HikvisionProtocolAuthenticator;
use App\Services\Hikvision\HikvisionRawLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\IpUtils;

class HikvisionPushController extends Controller
{
    public function __construct(
        private HikvisionCrypto $crypto,
        private HikvisionProtocolAuthenticator $authenticator,
        private HikvisionPayloadDecoder $decoder,
        private HikvisionRawLogService $rawLogs,
        private HikvisionDeviceRegistryService $registry,
        private HikvisionEventIngestionService $events,
        private HikvisionPersonIngestionService $people,
        private HikvisionCommandQueue $commands,
    ) {}

    public function authInfo(Request $request, string $devid): JsonResponse|Response
    {
        if ($this->blocked($request)) {
            return $this->json(['status' => 403, 'code' => '0x0020000a', 'errorMsg' => 'Forbidden.'], 403);
        }

        $rawLog = $this->rawLogs->record($request, 'AuthInfo', $devid);
        $payload = $this->decoder->decodeRequest($request, $this->deviceOrPlaceholder($devid));

        if ($payload === null) {
            $this->rawLogs->markProcessed($rawLog, 400);

            return $this->json(['status' => 400, 'code' => '0x0020000e', 'errorMsg' => 'Malformed payload.'], 400);
        }

        $device = $this->registry->register($devid, $payload);
        if ($device === null) {
            $this->rawLogs->markProcessed($rawLog, 400);

            return $this->json(['status' => 400, 'code' => '0x0020000b', 'errorMsg' => 'Invalid device ID.'], 400);
        }

        $this->authenticator->ensureCredentials($device);
        $challenge = $this->authenticator->issueChallenge($device);
        $this->registry->touch($device, $payload);

        $encryptionEnabled = (bool) config('hikvision.encryption.enabled', false);

        $response = [
            'data' => [
                'challenge' => $challenge,
                'iterations' => (int) $device->auth_iterations,
                'salt' => (string) $device->auth_salt,
                'isDataEncrypt' => $encryptionEnabled,
                'securityVersion' => $encryptionEnabled
                    ? array_map('intval', (array) config('hikvision.encryption.security_versions', [3, 4]))
                    : [],
            ],
        ];

        $this->rawLogs->markProcessed($rawLog, 200);

        return $this->json($response);
    }

    public function login(Request $request, string $devid): JsonResponse|Response
    {
        if ($this->blocked($request)) {
            return $this->json(['status' => 403, 'code' => '0x0020000a', 'errorMsg' => 'Forbidden.'], 403);
        }

        $rawLog = $this->rawLogs->record($request, 'Login', $devid);
        $device = HikvisionDevice::query()->where('device_id', $devid)->first();

        if ($device === null) {
            $this->rawLogs->markProcessed($rawLog, 401);

            return $this->json(['status' => 401, 'code' => '0x0020000f', 'errorMsg' => 'Invalid SessionID.'], 401);
        }

        if ($this->authenticator->locked($device)) {
            $this->rawLogs->markProcessed($rawLog, 401);

            return $this->respond($request, $device, [
                'status' => 401,
                'code' => '0x00200010',
                'errorMsg' => 'Device is locked.',
                'data' => [
                    'lockStatus' => 'lock',
                    'unlockTime' => (int) config('hikvision.auth.lock_seconds', 60),
                    'retryLoginTime' => 0,
                ],
            ], 401);
        }

        $this->authenticator->ensureCredentials($device);
        $payload = $this->decoder->decodeRequest($request, $device);

        if ($payload === null) {
            $this->rawLogs->markProcessed($rawLog, 400);

            return $this->respond($request, $device, [
                'status' => 400,
                'code' => '0x0020000e',
                'errorMsg' => 'Malformed payload.',
            ], 400);
        }

        $username = (string) ($payload['data']['username'] ?? ($payload['username'] ?? ''));
        $loginPassword = (string) ($payload['data']['loginPassword'] ?? ($payload['loginPassword'] ?? ''));

        // OTAP marks username optional; the password check still binds the request.
        $usernameMatches = $username === '' || $username === (string) $device->push_username;

        if (! $this->authenticator->authDisabled($device)
            && (! $usernameMatches || ! $this->authenticator->verifyLogin($device, $loginPassword))
        ) {
            $this->authenticator->recordFailedLogin($device);
            $this->rawLogs->markProcessed($rawLog, 401);
            $fresh = $device->fresh();

            return $this->respond($request, $device, [
                'status' => 401,
                'code' => '0x0020000f',
                'errorMsg' => 'Invalid SessionID.',
                'data' => [
                    'lockStatus' => $fresh?->locked_until?->isFuture() ? 'lock' : 'unlock',
                    'unlockTime' => max(10, (int) config('hikvision.auth.lock_seconds', 60)),
                    'retryLoginTime' => max(0, (int) config('hikvision.auth.max_login_attempts', 5) - (int) ($fresh?->login_attempts ?? 0)),
                ],
            ], 401);
        }

        $this->authenticator->recordSuccessfulLogin($device);
        $this->registry->markOnline($device);
        $challenge = $this->authenticator->issueChallenge($device);

        $this->rawLogs->markProcessed($rawLog, 200);

        $response = $this->respond($request, $device, [
            'status' => 200,
            'code' => '0x00000000',
            'errorMsg' => 'Succeeded.',
            'data' => [
                'commandInterval' => max(1, (int) config('hikvision.auth.command_interval', 5)),
                'errorDelay' => max(30, (int) config('hikvision.auth.error_delay', 30)),
            ],
        ]);

        $response->headers->set('My-Custom-Challenge', $challenge);

        return $response;
    }

    public function commandRequest(Request $request, string $devid): JsonResponse|Response
    {
        $device = $this->device($request);
        $rawLog = $this->rawLogs->record($request, 'CommandRequest', $devid);

        $list = $this->commands->pendingFor($device->device_id, (int) config('hikvision.commands.limit', 50));

        $this->registry->touch($device);
        $this->rawLogs->markProcessed($rawLog, 200);

        $response = [
            'status' => 200,
            'code' => '0x00000000',
            'errorMsg' => 'Succeeded.',
            'commandNum' => count($list),
        ];

        if ($list !== []) {
            $response['commandList'] = $list;
        }

        return $this->respond($request, $device, $response);
    }

    public function commandResult(Request $request, string $devid): JsonResponse|Response
    {
        $device = $this->device($request);
        $rawLog = $this->rawLogs->record($request, 'CommandResult', $devid);
        $payload = $this->decoder->decodeRequest($request, $device);

        if ($payload === null) {
            $this->rawLogs->markProcessed($rawLog, 400);

            return $this->respond($request, $device, [
                'status' => 400,
                'code' => '0x0020000e',
                'errorMsg' => 'Malformed payload.',
            ], 400);
        }

        $results = $payload['commandList'] ?? [];
        $results = is_array($results) ? $results : [];

        $uuids = array_values(array_filter(array_map(
            static fn (array $result): string => (string) ($result['UUID'] ?? ''),
            array_filter($results, 'is_array')
        )));

        $sentUuids = HikvisionDeviceCommand::query()
            ->where('device_id', $device->device_id)
            ->whereIn('uuid', $uuids)
            ->where('status', 'sent')
            ->pluck('uuid')
            ->map(static fn ($uuid): string => (string) $uuid)
            ->all();

        // `$isPending` was referenced below but never defined, so every
        // CommandResult threw and the device retried forever. Derive it from the
        // state we actually have: are there still commands in flight?
        $isPending = HikvisionDeviceCommand::query()
            ->where('device_id', $device->device_id)
            ->where('status', 'sent')
            ->exists();

        $this->commands->applyResults($device->device_id, $results);

        foreach ($results as $result) {
            $uuid = (string) ($result['UUID'] ?? '');
            if ($uuid === '' || ! in_array($uuid, $sentUuids, true)) {
                continue;
            }

            $command = HikvisionDeviceCommand::query()
                ->where('device_id', $device->device_id)
                ->where('uuid', $uuid)
                ->first();

            if ($command !== null) {
                $this->people->handleCommandResult($device, $command);
            }
        }

        $this->registry->touch($device);
        $this->rawLogs->markProcessed($rawLog, 200);

        return $this->respond($request, $device, [
            'status' => 200,
            'code' => '0x00000000',
            'errorMsg' => '',
            'isPendingCommand' => $isPending,
        ]);
    }

    public function event(Request $request, string $devid): JsonResponse|Response
    {
        $device = $this->device($request);
        $rawLog = $this->rawLogs->record($request, 'Event', $devid);
        $payload = $this->decoder->decodeRequest($request, $device);

        if ($payload === null) {
            $this->rawLogs->markProcessed($rawLog, 400);

            return $this->respond($request, $device, [
                'status' => 400,
                'code' => '0x0020000e',
                'errorMsg' => 'Malformed payload.',
            ], 400);
        }

        $items = $payload['eventList'] ?? [];
        $items = is_array($items) ? $items : [];

        $confirmations = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $uuid = (string) ($item['UUID'] ?? '');
            $this->events->ingestEventItem($device, $item, $rawLog?->id, $rawLog?->created_at);
            $confirmations[] = [
                'UUID' => $uuid,
                'status' => 200,
                'code' => '0x00000000',
                'errorMsg' => 'Succeeded.',
            ];
        }

        $this->registry->touch($device);
        $this->rawLogs->markProcessed($rawLog, 200);

        return $this->respond($request, $device, $confirmations);
    }

    /**
     * The terminal may attempt a firmware/upgrade exchange. Answering with the
     * spec's success envelope keeps it from retry-looping on a 404.
     */
    public function upgradeData(Request $request, string $devid): JsonResponse|Response
    {
        $device = $this->device($request);
        $rawLog = $this->rawLogs->record($request, 'UpgradeData', $devid);
        $this->rawLogs->markProcessed($rawLog, 200);

        return $this->respond($request, $device, [
            'status' => 200,
            'code' => '0x00000000',
            'errorMsg' => 'Succeeded.',
        ]);
    }

    public function upgradeStatus(Request $request, string $devid): JsonResponse|Response
    {
        $device = $this->device($request);
        $rawLog = $this->rawLogs->record($request, 'UpgradeStatus', $devid);
        $this->rawLogs->markProcessed($rawLog, 200);

        return $this->respond($request, $device, [
            'status' => 200,
            'code' => '0x00000000',
            'errorMsg' => 'Succeeded.',
        ]);
    }

    public function logout(Request $request, string $devid): JsonResponse|Response
    {
        $device = $this->device($request);
        $rawLog = $this->rawLogs->record($request, 'Logout', $devid);

        $this->registry->markLoggedOut($device);
        $this->rawLogs->markProcessed($rawLog, 200);

        return $this->respond($request, $device, [
            'status' => 200,
            'code' => '0x00000000',
            'errorMsg' => 'Succeeded.',
        ]);
    }

    public function unknownOperation(Request $request, string $devid): JsonResponse
    {
        if ($this->blocked($request)) {
            return $this->json(['status' => 403, 'code' => '0x0020000a', 'errorMsg' => 'Forbidden.'], 403);
        }

        $rawLog = $this->rawLogs->record($request, 'Unknown', $devid);
        $this->rawLogs->markProcessed($rawLog, 404);

        return $this->json([
            'status' => 404,
            'code' => '0x0020000c',
            'errorMsg' => 'Unsupported operation.',
        ], 404);
    }

    private function device(Request $request): HikvisionDevice
    {
        /** @var HikvisionDevice $device */
        $device = $request->attributes->get('hikvision_device');

        return $device;
    }

    private function deviceOrPlaceholder(string $devid): HikvisionDevice
    {
        return HikvisionDevice::query()->where('device_id', $devid)->first()
            ?? new HikvisionDevice(['device_id' => $devid]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function respond(Request $request, HikvisionDevice $device, array $payload, int $status = 200): JsonResponse|Response
    {
        if (! config('hikvision.encryption.enabled', true)) {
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
        $encrypted = $json === false ? null : $this->crypto->encryptPayload($json, $device, $material);

        if ($encrypted === null) {
            return $this->json([
                'status' => 500,
                'code' => '0x0020000e',
                'errorMsg' => 'Encryption failed.',
            ], 500);
        }

        return response($encrypted, $status, ['Content-Type' => 'application/octet-stream']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status);
    }

    private function blocked(Request $request): bool
    {
        $max = (int) config('hikvision.security.max_payload_bytes', 8388608);
        if ($max > 0 && strlen($request->getContent()) > $max) {
            return true;
        }

        $allowed = (array) config('hikvision.security.allowed_ips', []);
        if ($allowed === []) {
            return false;
        }

        $ip = (string) $request->ip();

        return ! IpUtils::checkIp($ip, $allowed);
    }
}
