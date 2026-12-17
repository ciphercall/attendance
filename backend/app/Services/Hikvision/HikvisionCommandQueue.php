<?php

namespace App\Services\Hikvision;

use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class HikvisionCommandQueue
{
    /**
     * A command already handed to the device is not offered again inside this
     * window. Comfortably longer than one command interval, short enough that a
     * genuinely lost command is retried well before the TTL.
     */
    private const REDELIVER_AFTER_SECONDS = 30;

    public function __construct(private HikvisionCommandBuilder $builder) {}

    /**
     * @param  array{url: string, data_format: string, data: string|null}  $command
     */
    public function enqueue(
        HikvisionDevice $device,
        string $commandType,
        array $command,
        ?string $employeeNo = null
    ): HikvisionDeviceCommand {
        // Repeating a sync must replace work the terminal has not collected yet,
        // not stack another copy behind it. Only never-sent rows are dropped.
        HikvisionDeviceCommand::query()
            ->where('device_id', $device->device_id)
            ->where('command_type', $commandType)
            ->where('status', 'pending')
            ->when($employeeNo !== null, fn ($query) => $query->where('employee_no', $employeeNo))
            ->delete();

        return HikvisionDeviceCommand::query()->create([
            'device_id' => $device->device_id,
            'employee_no' => $employeeNo,
            'command_type' => $commandType,
            'uuid' => (string) Str::uuid(),
            'url' => $command['url'],
            'data_format' => $command['data_format'],
            'command_data' => $command['data'],
            'status' => 'pending',
            'available_at' => Carbon::now(),
        ]);
    }

    public function queueUserSync(HikvisionDevice $device, string $employeeNo, string $name, array $credentials = []): void
    {
        // Record first and fall back to Modify when the person already exists.
        // This is the documented cross-firmware upsert; SetUp is documented as
        // "not every firmware has it", and when a firmware does not honour it as
        // a replace, a rename silently does nothing.
        $this->enqueue($device, 'user_setup', $this->builder->userRecord($employeeNo, $name, [
            'password' => $credentials['password'] ?? null,
        ]), $employeeNo);

        if (! empty($credentials['card_no'])) {
            $this->enqueue($device, 'card_setup', $this->builder->cardSetUp($employeeNo, (string) $credentials['card_no']), $employeeNo);
        }

        if (! empty($credentials['face_template'])) {
            // FDSetUp fails with `deviceUserAlreadyExistFace` once the FPID has a
            // face, so a retaken photo — or any later rename that re-sends the
            // stored template — would silently never replace it. Use FDModify
            // when this terminal has already accepted a face for the employee.
            $replace = $this->faceAlreadyAccepted($device->device_id, $employeeNo);

            $this->enqueue(
                $device,
                $replace ? 'face_modify' : 'face_setup',
                $replace
                    ? $this->builder->faceModify($employeeNo, (string) $credentials['face_template'])
                    : $this->builder->faceSetUp($employeeNo, (string) $credentials['face_template']),
                $employeeNo
            );
        }

        foreach ((array) ($credentials['fingerprints'] ?? []) as $fingerprint) {
            $fingerId = (int) ($fingerprint['finger_id'] ?? 1);
            $template = (string) ($fingerprint['template'] ?? '');
            if ($template === '') {
                continue;
            }
            $this->enqueue($device, 'fingerprint_setup', $this->builder->fingerprintSetUp($employeeNo, $fingerId, $template), $employeeNo);
        }
    }

    /**
     * Did this terminal already accept a face for the employee?
     *
     * Only an `acked` setup counts: a pending or failed one has not been
     * confirmed by the device, so a first attempt is still the right command.
     */
    private function faceAlreadyAccepted(string $deviceId, string $employeeNo): bool
    {
        return HikvisionDeviceCommand::query()
            ->where('device_id', $deviceId)
            ->where('employee_no', $employeeNo)
            ->where('command_type', 'face_setup')
            ->where('status', 'acked')
            ->exists();
    }

    public function queueUserDelete(HikvisionDevice $device, string $employeeNo): void
    {
        $this->enqueue($device, 'user_delete', $this->builder->userDelete($employeeNo), $employeeNo);
    }

    /**
     * True while a delete for this employee has not been applied yet. Used to
     * stop a user-list reply from resurrecting somebody we are removing.
     */
    public function hasOpenDelete(HikvisionDevice $device, string $employeeNo): bool
    {
        return HikvisionDeviceCommand::query()
            ->where('device_id', $device->device_id)
            ->where('employee_no', $employeeNo)
            ->where('command_type', 'user_delete')
            ->whereIn('status', ['pending', 'sent'])
            ->exists();
    }

    public function queueUserSearch(HikvisionDevice $device, int $position = 0, int $maxResults = 30, ?string $employeeNo = null): void
    {
        $this->enqueue($device, 'user_search', $this->builder->userSearch($position, $maxResults), $employeeNo);
    }

    /**
     * Force a roster-wide user search from position 0.
     *
     * A plain {@see queueUserSearch()} would leave an earlier pending search in
     * the outbox (enqueue() only drops never-sent rows for the same
     * command+employee), so a rebuild could read a stale page mid-sweep. Mark
     * every open user_search on this terminal superseded first — using the same
     * terminal `failed` + `error` shape the TTL expiry in pendingFor() writes,
     * mirroring ZKTeco's forceQueueUsersQuery() — then queue the fresh search.
     * Only read-back work is superseded; nothing destructive is queued.
     */
    public function queueUserSearchForced(HikvisionDevice $device, int $maxResults = 30): void
    {
        HikvisionDeviceCommand::query()
            ->where('device_id', $device->device_id)
            ->where('command_type', 'user_search')
            ->whereIn('status', ['pending', 'sent'])
            ->update([
                'status' => 'failed',
                'error' => 'Superseded by a forced roster rebuild.',
                'updated_at' => Carbon::now(),
            ]);

        $this->queueUserSearch($device, 0, $maxResults);
    }

    /**
     * The paging window a queued user_search asked for, read back from its
     * `command_data` (base64-encoded JSON — see HikvisionCommandBuilder::
     * jsonCommand). The reply to a search does not reliably echo the requested
     * position or page size, so ingestion needs the request to know whether
     * another page remains.
     *
     * @return array{position: int, maxResults: int}|null
     */
    public function searchRequestFor(HikvisionDeviceCommand $command): ?array
    {
        $sent = $this->decodedJson($command);
        $cond = is_array($sent) ? ($sent['UserInfoSearchCond'] ?? null) : null;

        if (! is_array($cond)) {
            return null;
        }

        return [
            'position' => max(0, (int) ($cond['searchResultPosition'] ?? 0)),
            'maxResults' => max(1, (int) ($cond['maxResults'] ?? 30)),
        ];
    }

    public function queueCardSearch(HikvisionDevice $device, int $position = 0, int $maxResults = 30): void
    {
        $this->enqueue($device, 'card_search', $this->builder->cardSearch($position, $maxResults));
    }

    public function queueFingerprintUpload(HikvisionDevice $device, string $employeeNo, int $fingerId = 1): void
    {
        $this->enqueue($device, 'fingerprint_upload', $this->builder->fingerprintUpload($employeeNo, $fingerId), $employeeNo);
    }

    public function queueFaceSearch(HikvisionDevice $device, string $employeeNo): void
    {
        $this->enqueue($device, 'face_search', $this->builder->faceSearch($employeeNo), $employeeNo);
    }

    public function queueDeviceInfo(HikvisionDevice $device): void
    {
        $this->enqueue($device, 'device_info', $this->builder->deviceInfo());
    }

    /**
     * Ask the device to dump its own stored access-event log. This is the pull
     * path: it works over the command channel even when push is broken, and it
     * can recover punches that were never pushed.
     */
    public function queueEventQuery(HikvisionDevice $device, string $startTime, string $endTime, int $position = 0): void
    {
        $this->enqueue($device, 'acs_event', $this->builder->eventQuery($startTime, $endTime, $position));
    }

    /**
     * @return array<int, array{UUID: string, URL: string, dataFormat: string, data: string|null}>
     */
    public function pendingFor(string $deviceId, int $limit = 50): array
    {
        $cap = max(1, (int) config('hikvision.commands.max_per_poll', 50));
        $limit = max(1, min($cap, $limit));

        return DB::transaction(function () use ($deviceId, $limit): array {
            $ttl = max(1, (int) config('hikvision.commands.ttl_minutes', 120));

            HikvisionDeviceCommand::query()
                ->where('device_id', $deviceId)
                ->whereIn('status', ['pending', 'sent'])
                ->whereRaw('COALESCE(sent_at, created_at) < ?', [Carbon::now()->subMinutes($ttl)])
                ->update([
                    'status' => 'failed',
                    'error' => 'Expired before the device collected the command.',
                    'updated_at' => Carbon::now(),
                ]);

            $commands = HikvisionDeviceCommand::query()
                ->where('device_id', $deviceId)
                ->whereIn('status', ['pending', 'sent'])
                ->where(function ($query): void {
                    $query->whereNull('available_at')
                        ->orWhere('available_at', '<=', Carbon::now());
                })
                // Never hand the same command back on the next poll. A `sent`
                // row is only retried once the redelivery window has passed,
                // otherwise a bulk sync re-delivers the first batch forever,
                // burns its attempts and starves everything queued behind it.
                ->where(function ($query): void {
                    $query->where('status', 'pending')
                        ->orWhere('sent_at', '<=', Carbon::now()->subSeconds(self::REDELIVER_AFTER_SECONDS));
                })
                // Fresh work first, then stragglers.
                ->orderByRaw("case when status = 'pending' then 0 else 1 end")
                ->orderBy('id')
                ->limit($limit)
                ->lockForUpdate()
                ->get();

            $maxAttempts = max(1, (int) config('hikvision.commands.max_attempts', 3));
            $payload = [];

            foreach ($commands as $command) {
                if ((int) $command->attempts >= $maxAttempts) {
                    $command->forceFill([
                        'status' => 'failed',
                        'error' => 'Command exceeded the maximum delivery attempts.',
                    ])->save();

                    continue;
                }

                $command->forceFill([
                    'status' => 'sent',
                    'sent_at' => $command->sent_at ?? Carbon::now(),
                    'attempts' => (int) $command->attempts + 1,
                ])->save();

                $payload[] = [
                    'UUID' => (string) $command->uuid,
                    'URL' => (string) $command->url,
                    'dataFormat' => (string) $command->data_format,
                    'data' => (string) ($command->command_data ?? ''),
                ];
            }

            return $payload;
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $results
     * @return array<int, array{UUID: string, status: int, code: string, errorMsg: string}>
     */
    public function applyResults(string $deviceId, array $results): array
    {
        $responses = [];

        foreach ($results as $result) {
            $uuid = (string) ($result['UUID'] ?? '');
            if ($uuid === '') {
                continue;
            }

            $command = HikvisionDeviceCommand::query()
                ->where('device_id', $deviceId)
                ->where('uuid', $uuid)
                ->where('status', 'sent')
                ->first();

            if ($command === null) {
                $responses[] = [
                    'UUID' => $uuid,
                    'status' => 200,
                    'code' => '0x00000000',
                    'errorMsg' => 'Succeeded.',
                ];

                continue;
            }

            $resultStatus = (int) ($result['status'] ?? ($result['resultStatus'] ?? 200));
            $resultCode = (string) ($result['code'] ?? ($result['resultCode'] ?? '0x00000000'));
            $resultData = $result['data'] ?? null;

            if (is_array($resultData)) {
                $resultData = json_encode($resultData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }

            $command->forceFill([
                'status' => $resultStatus === 200 ? 'acked' : 'failed',
                'acked_at' => Carbon::now(),
                'result_status' => $resultStatus,
                'result_code' => $resultCode,
                'result_message' => isset($result['errorMsg']) && is_scalar($result['errorMsg']) ? (string) $result['errorMsg'] : null,
                'result_data' => is_scalar($resultData) ? (string) $resultData : null,
            ])->save();

            // A Record that failed because the person already exists is the
            // normal path for an update, not an error: retry once with Modify so
            // a rename lands on a terminal that already holds the employee.
            if ($resultStatus !== 200 && $this->isAlreadyExistsResult($resultCode, $command->result_message ?? null)) {
                $url = (string) ($command->url ?? '');

                if ($url !== '' && str_contains($url, 'AccessControl/FingerPrint/SetUp')) {
                    // An occupied finger slot rejects the set. Delete it first,
                    // then re-send the same fingerData. The generic person
                    // Modify below reads UserInfo.name, which a fingerprint
                    // payload does not carry, so it silently did nothing.
                    $this->enqueueFingerprintReplaceFor($command);
                } elseif ($url !== '' && str_contains($url, 'FDLib/FDSetUp')) {
                    // A second face for an FPID that already has one is rejected
                    // with deviceUserAlreadyExistFace; FDModify is the way to
                    // replace it.
                    $this->enqueueFaceModifyFor($command);
                } else {
                    $this->enqueueModifyFor($command);
                }
            }

            $responses[] = [
                'UUID' => $uuid,
                'status' => 200,
                'code' => '0x00000000',
                'errorMsg' => 'Succeeded.',
            ];
        }

        return $responses;
    }

    public function hasPending(string $deviceId): bool
    {
        return HikvisionDeviceCommand::query()
            ->where('device_id', $deviceId)
            ->whereIn('status', ['pending', 'sent'])
            ->exists();
    }

    /**
     * Whether a failed command means "this person already exists".
     *
     * Firmware differs in the exact code string, so match the documented family
     * of shapes rather than one literal. See docs/HIKVISION_PUSH_SDK.md.
     */
    private function isAlreadyExistsResult(string $code, ?string $message): bool
    {
        $haystack = strtolower($code.' '.($message ?? ''));

        foreach (['deviceuseralreadyexist', 'employeenoalreadyexist', 'useralreadyexist', 'already exist'] as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        // statusCode 6 is the documented "invalid content / duplicate" family.
        return str_contains($haystack, 'statuscode: 6') || preg_match('/\b0x0000?0006\b/', $haystack) === 1;
    }

    /**
     * Turn a failed Record into the Modify that should have followed it, reusing
     * the name/password from the Record we sent. Skipped if a Modify is already
     * open for the employee, so a redelivered ack cannot stack duplicates.
     */
    private function enqueueModifyFor(HikvisionDeviceCommand $command): void
    {
        $device = HikvisionDevice::query()->where('device_id', $command->device_id)->first();
        $employeeNo = trim((string) $command->employee_no);

        if ($device === null || $employeeNo === '') {
            return;
        }

        $alreadyQueued = HikvisionDeviceCommand::query()
            ->where('device_id', $command->device_id)
            ->where('employee_no', $employeeNo)
            ->whereIn('status', ['pending', 'sent'])
            ->where('url', 'like', '%UserInfo/Modify%')
            ->exists();

        if ($alreadyQueued) {
            return;
        }

        $name = $this->sentNameFrom($command);

        if ($name === '') {
            return;
        }

        $this->enqueue($device, 'user_setup', $this->builder->userModify($employeeNo, $name), $employeeNo);
    }

    /**
     * Turn a rejected fingerprint set into delete-then-set.
     *
     * A terminal that already holds a template in that finger slot rejects the
     * set. Clearing the slot first is the only way to write over it; the
     * template travels in the command we already sent, so it is read back out
     * of that row rather than recomputed.
     *
     * Delete is enqueued before set so the device applies them in order.
     */
    private function enqueueFingerprintReplaceFor(HikvisionDeviceCommand $command): void
    {
        $device = HikvisionDevice::query()->where('device_id', $command->device_id)->first();
        $employeeNo = trim((string) $command->employee_no);

        if ($device === null || $employeeNo === '') {
            return;
        }

        $sent = $this->decodedJson($command);
        $config = is_array($sent) ? ($sent['FingerPrintCfg'] ?? []) : [];

        if (! is_array($config)) {
            return;
        }

        $template = trim((string) ($config['fingerData'] ?? ''));
        $fingerId = max(1, (int) ($config['fingerPrintID'] ?? 1));

        // Never enqueue a set with an empty template: the device would accept the
        // call shape and store nothing, which looks like success.
        if ($template === '') {
            Log::warning('hikvision.fingerprint_replace_skipped', [
                'device_id' => $command->device_id,
                'employee_no' => $employeeNo,
                'reason' => 'no-finger-data-in-sent-command',
            ]);

            return;
        }

        // A redelivered ack must not stack duplicates.
        $alreadyQueued = HikvisionDeviceCommand::query()
            ->where('device_id', $command->device_id)
            ->where('employee_no', $employeeNo)
            ->whereIn('status', ['pending', 'sent'])
            ->where(function ($builder): void {
                $builder->where('url', 'like', '%AccessControl/FingerPrint/Delete%')
                    ->orWhere('url', 'like', '%AccessControl/FingerPrint/SetUp%');
            })
            ->exists();

        if ($alreadyQueued) {
            return;
        }

        $this->enqueue($device, 'fingerprint_delete', $this->builder->fingerprintDelete($employeeNo, $fingerId), $employeeNo);
        $this->enqueue($device, 'fingerprint_setup', $this->builder->fingerprintSetUp($employeeNo, $fingerId, $template), $employeeNo);
    }

    /**
     * The name carried by a queued command. `command_data` is stored
     * base64-encoded (see HikvisionCommandBuilder::jsonCommand), so it has to be
     * decoded before it can be read — decoding it directly as JSON silently
     * returned nothing and killed the Record-to-Modify fallback.
     */
    private function sentNameFrom(HikvisionDeviceCommand $command): string
    {
        $sent = $this->decodedJson($command);
        $userInfo = is_array($sent) ? ($sent['UserInfo'] ?? []) : [];

        return is_array($userInfo) ? trim((string) ($userInfo['name'] ?? '')) : '';
    }

    /**
     * Turn a rejected face upload into the FDModify call that replaces it.
     * The image is carried in the multipart body, so it is read back out of the
     * command we already sent rather than fetched again.
     */
    private function enqueueFaceModifyFor(HikvisionDeviceCommand $command): void
    {
        $device = HikvisionDevice::query()->where('device_id', $command->device_id)->first();
        $employeeNo = trim((string) $command->employee_no);

        if ($device === null || $employeeNo === '') {
            return;
        }

        $alreadyQueued = HikvisionDeviceCommand::query()
            ->where('device_id', $command->device_id)
            ->where('employee_no', $employeeNo)
            ->whereIn('status', ['pending', 'sent'])
            ->where('url', 'like', '%FDLib/FDModify%')
            ->exists();

        if ($alreadyQueued) {
            return;
        }

        $image = $this->faceImageFrom($command);
        if ($image === '') {
            return;
        }

        $this->enqueue($device, 'face_setup', $this->builder->faceModify($employeeNo, $image), $employeeNo);
    }

    /**
     * Recover the base64 JPEG from a face command's multipart body. The body is
     * base64-encoded on the row; the image sits after the `img` part header.
     */
    private function faceImageFrom(HikvisionDeviceCommand $command): string
    {
        $body = base64_decode((string) $command->command_data, true);
        if (! is_string($body) || $body === '') {
            return '';
        }

        $marker = "Content-Type: image/jpeg\r\n\r\n";
        $at = strpos($body, $marker);
        if ($at === false) {
            return '';
        }

        $image = substr($body, $at + strlen($marker));
        $end = strpos($image, "\r\n--");
        if ($end !== false) {
            $image = substr($image, 0, $end);
        }

        return base64_encode($image);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodedJson(HikvisionDeviceCommand $command): ?array
    {
        $raw = (string) $command->command_data;
        $json = base64_decode($raw, true);
        $json = is_string($json) && $json !== '' ? $json : $raw;

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : null;
    }
}
