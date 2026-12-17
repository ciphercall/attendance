<?php

namespace App\Services\ZKTeco;

use App\Models\AttendanceDevice;
use App\Models\ZktecoDeviceUser;
use App\Services\Devices\BiometricTemplatePropagationService;
use App\Services\Devices\DeviceUserSyncService;
use App\Services\Devices\DeviceUserTemplateService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ZktecoDeviceUserImportService
{
    private const PACKET_CACHE_TTL_SECONDS = 600;

    /**
     * A reply that would remove more than this share of the mirrored roster is
     * treated as truncated rather than as mass deletion. Matches the ERP
     * directory prune guard, where an 85.8% sweep was the legitimate case.
     */
    private const RECONCILE_MIN_RATIO = 0.8;

    public function __construct(private DeviceCommandQueue $commandQueue) {}

    public function upsertFromTabledata(string $deviceSn, string $body): int
    {
        return $this->upsertFromRows($deviceSn, $this->parseUserTabledata($body));
    }

    public function upsertFromUserInfo(string $deviceSn, string $body): int
    {
        return $this->upsertFromRows($deviceSn, $this->parseUserInfoPayload($body));
    }

    /**
     * @param  array<int, array<string, string>>  $rows
     */
    public function upsertFromRows(string $deviceSn, array $rows): int
    {
        if (empty($rows)) {
            return 0;
        }

        $sectorId = $this->resolveSectorIdForDevice($deviceSn);
        $count = 0;

        foreach ($rows as $row) {
            $pin = isset($row['pin']) ? (int) $row['pin'] : 0;
            if ($pin <= 0) {
                continue;
            }

            $user = ZktecoDeviceUser::withTrashed()->firstOrNew([
                'device_sn' => $deviceSn,
                'pin' => $pin,
            ]);

            if ($user->trashed()) {
                if ($this->commandQueue->hasDeleteCommandsForPin($deviceSn, $pin)) {
                    continue;
                }

                $user->restore();
            }

            $this->applyRowToUser($user, $row, $sectorId, $pin);
            $user->save();
            $count++;

            try {
                app(DeviceUserSyncService::class)->recordZktecoImport($user);
            } catch (\Throwable $e) {
                Log::warning('zkteco.device_sync_hook_failed', [
                    'device_sn' => $deviceSn,
                    'pin' => $pin,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $count;
    }

    /**
     * @param  array<int, array<string, string>>  $rows
     */
    public function reconcileToPins(string $deviceSn, array $rows): int
    {
        if (empty($rows)) {
            return 0;
        }

        $pins = collect($rows)
            ->map(fn ($row) => isset($row['pin']) ? (int) $row['pin'] : 0)
            ->filter(fn ($pin) => $pin > 0)
            ->unique()
            ->values();

        if ($pins->isEmpty()) {
            return 0;
        }

        $mirrorCount = ZktecoDeviceUser::query()
            ->where('device_sn', $deviceSn)
            ->where('status', '!=', 'deleted')
            ->count();

        // Reconcile is destructive: every local PIN missing from the reply is
        // soft-deleted. A truncated reply is indistinguishable from a terminal
        // that genuinely lost those users, so a short list must never reconcile
        // on its own.
        $decision = $this->mayReconcile($pins->count(), $mirrorCount);

        if (! $decision['ok']) {
            Log::warning('zkteco.roster_reconcile_skipped', [
                'device_sn' => $deviceSn,
                'parsed' => $pins->count(),
                'mirror' => $mirrorCount,
                'reason' => $decision['reason'],
            ]);

            return 0;
        }

        return $this->softDeleteUsers(
            ZktecoDeviceUser::query()
                ->where('device_sn', $deviceSn)
                ->whereNotIn('pin', $pins->all())
        );
    }

    /**
     * Decide whether a user-table reply is safe to reconcile against.
     *
     * Reconcile is destructive — it soft-deletes every local PIN the reply
     * omits — so the reply must be shown to be plausible before it is trusted.
     *
     * The upload's declared `count` is deliberately NOT used. It was treated as
     * a roster size, but a paginated reply carries one packet's row count there:
     * a 128-row packet from a 1200-user terminal matched its own declared count
     * exactly, which would have authorised deleting every user not in the
     * packet. It cannot gate a destructive operation, so it does not.
     *
     * Instead the reply is compared against what we already mirror: a reply
     * that would remove most of the roster is refused. The 0.8 threshold is the
     * same constant the ERP directory prune uses, where an 85.8% sweep was the
     * legitimate case and anything lower is treated as data loss.
     *
     * @return array{ok: bool, reason: ?string}
     */
    private function mayReconcile(int $parsedCount, int $mirrorCount): array
    {
        if ($parsedCount <= 0) {
            return ['ok' => false, 'reason' => 'empty-reply'];
        }

        // Nothing mirrored: any reply is an improvement and cannot delete.
        if ($mirrorCount <= 0) {
            return ['ok' => true, 'reason' => null];
        }

        if ($parsedCount < (int) floor($mirrorCount * self::RECONCILE_MIN_RATIO)) {
            return ['ok' => false, 'reason' => 'implausible-drop'];
        }

        return ['ok' => true, 'reason' => null];
    }

    /**
     * Record the largest roster we have ever observed for this terminal.
     *
     * This is a high-water mark, not the device's roster size: it is the most
     * distinct PINs ever seen in one accumulated reply, so it is a lower bound.
     * It only ever rises — a smaller reply says nothing about what the terminal
     * holds, it may simply be one page.
     */
    public function recordObservedRosterSize(string $deviceSn, int $distinctPins): void
    {
        if ($distinctPins <= 0 || $deviceSn === '') {
            return;
        }

        $device = AttendanceDevice::query()
            ->where('device_sn', $deviceSn)
            ->orWhere('device_identifier', $deviceSn)
            ->first();

        if ($device === null) {
            return;
        }

        // A decline is not an observation: a smaller reply is likely one packet.
        if ((int) $device->observed_user_high_water >= $distinctPins) {
            return;
        }

        $device->forceFill([
            'observed_user_high_water' => $distinctPins,
            'observed_user_high_water_at' => now(),
        ])->save();
    }

    public function accumulatePacketRows(string $deviceSn, int $cmdId, int $packCnt, int $packIdx, string $body): array
    {
        $rows = $this->parseUserTabledata($body);

        if ($packCnt <= 1) {
            return $rows;
        }

        $cacheKey = $this->packetCacheKey($deviceSn, $cmdId);
        $accumulated = Cache::get($cacheKey, []);

        foreach ($rows as $row) {
            $pin = isset($row['pin']) ? (int) $row['pin'] : 0;
            if ($pin <= 0) {
                continue;
            }

            $accumulated[$pin] = $row;
        }

        if ($packIdx < $packCnt) {
            Cache::put($cacheKey, $accumulated, self::PACKET_CACHE_TTL_SECONDS);

            return $accumulated;
        }

        Cache::forget($cacheKey);

        return array_values($accumulated);
    }

    public function resolveSectorIdForDevice(string $deviceSn): ?int
    {
        $device = AttendanceDevice::query()
            ->where('device_type', 'zkteco')
            ->where('status', 'approved')
            ->where(function ($query) use ($deviceSn) {
                $query->where('device_sn', $deviceSn)
                    ->orWhere('device_identifier', $deviceSn);
            })
            ->first();

        if (! $device || $device->sector_id === null) {
            return null;
        }

        $sectorId = (int) $device->sector_id;

        return $sectorId > 0 ? $sectorId : null;
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function parseUserTabledata(string $body): array
    {
        $segments = preg_split('/(?=user\s+uid=|user\s+pin=|uid=\d+\tcardno=)/i', trim($body));
        $rows = [];

        foreach ($segments as $segment) {
            $segment = trim($segment);
            if ($segment === '') {
                continue;
            }

            $segment = preg_replace('/^user\s+/i', '', $segment);

            $row = $this->parseKeyValueLine($segment);
            if (! empty($row) && array_key_exists('pin', $row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * A `userpic` dump: the terminal's profile JPEG for a person.
     *
     * Deliberately stores nothing. A profile picture is not an enrolment image,
     * and filing it as a `face` template would make same-model propagation push
     * the wrong picture to every peer terminal.
     *
     * The return value means "handled", not "stored": it is what lets the caller
     * mark the raw row processed and ack a count instead of ERROR. ERROR is the
     * one reply that makes a terminal re-send, and this body is deterministic —
     * so an ERROR here loops the same 62 KB photo forever and blocks the punches
     * queued behind it (VGU6251500098, 2026-12-10).
     */
    public function ingestUserPic(string $deviceSn, string $body): int
    {
        $body = trim($body);

        if ($body === '') {
            return 0;
        }

        $pin = preg_match('/\bpin\s*=\s*(\d+)/i', $body, $matches) === 1 ? (int) $matches[1] : null;
        $filename = preg_match('/\bfilename\s*=\s*([^\t\r\n]+)/i', $body, $matches) === 1
            ? trim($matches[1])
            : null;
        $hasImage = preg_match('/\b(content|photo|tmp)\s*=\s*\S+/i', $body) === 1;

        if (! $hasImage) {
            Log::warning('zkteco.userpic_without_image', [
                'device_sn' => $deviceSn,
                'pin' => $pin,
                'bytes' => strlen($body),
            ]);

            return 0;
        }

        Log::info('zkteco.userpic_handled', [
            'device_sn' => $deviceSn,
            'pin' => $pin,
            'filename' => $filename,
            'bytes' => strlen($body),
            'stored' => false,
            'note' => 'Profile photo acknowledged; not stored as a face template.',
        ]);

        return 1;
    }

    /**
     * Rows from a `tabledata` upload for the biometric tables requested by
     * DeviceCommandQueue::queueBiometricQuery(). The ADMS payload for these
     * tables is one record per line, `Key=Value` separated by tabs.
     *
     * @return array<int, array<string, string>>
     */
    public function parseBiometricTabledata(string $body): array
    {
        $rows = [];

        foreach (preg_split('/\r?\n/', trim($body)) ?: [] as $line) {
            $line = trim((string) $line);
            if ($line === '') {
                continue;
            }

            $row = $this->parseKeyValueLine($line);
            if (! empty($row) && isset($row['pin']) && (int) $row['pin'] > 0) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Store harvested face photos / fingerprint templates into the canonical
     * template store, then let propagation reach same-model devices.
     *
     * @param  'biodata'|'biophoto'  $table
     * @return int rows that produced a template
     */
    public function ingestBiometricRows(string $deviceSn, string $table, array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        $stored = 0;
        $sourceDevice = AttendanceDevice::query()
            ->where('device_type', 'zkteco')
            ->where(function ($query) use ($deviceSn): void {
                $query->where('device_sn', $deviceSn)->orWhere('device_identifier', $deviceSn);
            })
            ->first();
        $sourceId = (int) ($sourceDevice?->id ?? 0);

        foreach ($rows as $row) {
            $pin = (int) ($row['pin'] ?? 0);
            if ($pin <= 0) {
                continue;
            }

            if ($table === 'biodata') {
                // SenseFace 3A names these fields the ADMS way: the template is
                // `tmp`, the finger is `no`. Only reading template/fingerid meant
                // every real biodata dump stored nothing, so the cdata ack was
                // ERROR and the terminal re-sent the same template forever
                // (VGU6251500098, 2026-12-09: 1,492-byte pin=2344 row every 5s).
                $template = trim((string) ($row['template'] ?? $row['tmp'] ?? ''));
                if ($template === '') {
                    continue;
                }

                $fingerId = (int) ($row['fingerid'] ?? $row['finger_id'] ?? $row['no'] ?? $row['index'] ?? 0);
                $result = app(DeviceUserTemplateService::class)
                    ->store($pin, 'zkteco', 'fingerprint', $template, 'zkteco-template', $fingerId, $sourceId ?: null);

                if ($result !== null) {
                    $stored++;
                    $this->propagateBiometrics($pin, $sourceId, $result->wasRecentlyCreated || $result->wasChanged('template_hash'));
                }

                continue;
            }

            if ($table === 'biophoto') {
                $content = trim((string) ($row['content'] ?? $row['tmp'] ?? ''));
                if ($content === '') {
                    continue;
                }

                $result = app(DeviceUserTemplateService::class)
                    ->store($pin, 'zkteco', 'face', $content, 'zkteco-template', 0, $sourceId ?: null);

                if ($result !== null) {
                    $stored++;
                    $this->propagateBiometrics($pin, $sourceId, $result->wasRecentlyCreated || $result->wasChanged('template_hash'));
                }
            }
        }

        return $stored;
    }

    private function propagateBiometrics(int $employeeId, int $sourceDeviceId, bool $changed): void
    {
        if (! $changed) {
            return;
        }

        try {
            app(BiometricTemplatePropagationService::class)
                ->propagate($employeeId, 'zkteco', $sourceDeviceId);
        } catch (\Throwable $e) {
            Log::warning('zkteco.biometric_propagation_failed', [
                'employee_id' => $employeeId,
                'source_device_id' => $sourceDeviceId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function parseUserInfoPayload(string $body): array
    {
        $rows = [];

        foreach (preg_split('/\r?\n/', trim($body)) ?: [] as $line) {
            $line = trim((string) $line);
            if ($line === '') {
                continue;
            }

            $row = $this->parseKeyValueLine($line);
            if (! empty($row) && isset($row['pin']) && (int) $row['pin'] > 0) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    private function parseKeyValueLine(string $segment): array
    {
        $parts = preg_split('/\t+/', $segment);
        $row = [];

        foreach ($parts as $part) {
            $part = trim($part);
            if (! str_contains($part, '=')) {
                continue;
            }

            [$key, $val] = explode('=', $part, 2);
            $row[strtolower(trim($key))] = trim($val);
        }

        return $row;
    }

    /**
     * @param  array<string, string>  $row
     */
    private function applyRowToUser(ZktecoDeviceUser $user, array $row, ?int $sectorId, int $pin): void
    {
        $disabled = ((string) ($row['disable'] ?? $row['disabled'] ?? '0')) === '1';
        $cardNo = trim((string) ($row['cardno'] ?? $row['card'] ?? ''));

        // The terminal is the authority on what it stores. `sent_name` keeps
        // our last request so the panel can show "the device kept its old name"
        // instead of silently mirroring the failure.
        $reportedName = (string) ($row['name'] ?? '');
        if ($reportedName !== '') {
            $user->name = $reportedName;
        }

        if (filled($user->sent_name) && trim($reportedName) === trim((string) $user->sent_name)) {
            $user->name_confirmed_at = now();
        }

        $user->privilege = (int) ($row['privilege'] ?? 0);
        $user->card_no = $cardNo !== '' ? $cardNo : null;
        $user->group_id = (int) ($row['group'] ?? 1);
        $user->disabled = $disabled;
        $user->status = $disabled ? 'inactive' : 'active';

        $password = $this->extractDevicePasswordFromRow($row);
        if ($password !== null) {
            $user->device_password = $password;
        }

        if (! $user->exists) {
            $user->employee_id = $pin;
        }

        if ($sectorId !== null && $user->sector_id === null) {
            $user->sector_id = $sectorId;
        }
    }

    private function softDeleteUsers(Builder $query): int
    {
        $count = 0;

        $query->get()->each(function (ZktecoDeviceUser $user) use (&$count) {
            if ($user->trashed()) {
                return;
            }

            $user->status = 'deleted';
            $user->save();
            $user->delete();
            $count++;
        });

        return $count;
    }

    private function packetCacheKey(string $deviceSn, int $cmdId): string
    {
        return 'zkteco:user-import:'.$deviceSn.':'.$cmdId;
    }

    /**
     * @param  array<string, string>  $row
     */
    private function extractDevicePasswordFromRow(array $row): ?string
    {
        $password = $row['password'] ?? $row['passwd'] ?? null;
        if ($password === null) {
            return null;
        }

        $password = trim((string) $password);

        return $password !== '' ? $password : null;
    }
}
