<?php

namespace App\Services\Devices\Adapters;

use App\Models\AttendanceDevice;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceUser;
use App\Services\Devices\DeviceUserTemplateService;
use App\Services\Hikvision\HikvisionCommandQueue;
use App\Services\Hikvision\HikvisionDeviceResolver;
use App\Support\Devices\DeviceSafeName;

class HikvisionUserSyncAdapter implements DeviceUserSyncAdapter
{
    public function __construct(
        private HikvisionCommandQueue $queue,
        private DeviceUserTemplateService $templates,
        private HikvisionDeviceResolver $resolver,
    ) {}

    public function push(AttendanceDevice $device, int $employeeId, string $name): bool
    {
        $hikvision = $this->deviceFor($device);
        if ($hikvision === null || $employeeId <= 0) {
            return false;
        }

        $fingerprints = [];
        foreach ($this->templates->fingerprints($employeeId, 'hikvision') as $template) {
            if ($template->template === null) {
                continue;
            }
            $fingerprints[] = [
                'finger_id' => (int) $template->finger_id,
                'template' => (string) $template->template,
            ];
        }

        // Card and keypad password are portable across vendors; face and
        // fingerprint templates are not.
        $this->queue->queueUserSync($hikvision, (string) $employeeId, DeviceSafeName::forHikvision($name), [
            'password' => $this->templates->latestAnyVendor($employeeId, 'password', ['hikvision', 'zkteco'])?->template,
            'card_no' => $this->templates->latestAnyVendor($employeeId, 'card', ['hikvision', 'zkteco'])?->template,
            'face_template' => $this->templates->latest($employeeId, 'hikvision', 'face')?->template,
            'fingerprints' => $fingerprints,
        ]);

        // ZKTeco records the device user when the command is queued, so the
        // Register Users list reflects the enrolment immediately. Hikvision only
        // wrote the row on ack, which left the list empty whenever the ack was
        // missed or the command was queued before that path existed.
        $this->recordQueuedUser($hikvision, (string) $employeeId, DeviceSafeName::forHikvision($name));

        if (config('hikvision.sync.query_after_push', false)) {
            $this->queue->queueUserSearch(
                $hikvision,
                0,
                (int) config('hikvision.sync.user_query_limit', 30),
                (string) $employeeId
            );
        }

        return true;
    }

    /**
     * Mirrors ZKTeco's queue-time row so the list is populated before the device
     * answers. Status stays 'pending' until the ack promotes it to 'active'.
     */
    private function recordQueuedUser(HikvisionDevice $hikvision, string $employeeNo, string $name): void
    {
        $user = HikvisionDeviceUser::query()->firstOrNew([
            'device_id' => $hikvision->device_id,
            'employee_no' => $employeeNo,
        ]);

        // Record only what we ASKED for. `name` must stay the device's own report,
        // exactly as it does for ZKTeco: writing the request into both columns
        // made `name === sent_name` always true, so the panel showed "Name
        // applied" even when the terminal ignored the write.
        if ($name !== '') {
            $user->sent_name = $name;
            $user->name_confirmed_at = null;
        }

        if (is_numeric($employeeNo) && (int) $employeeNo > 0) {
            $user->employee_id = (int) $employeeNo;
        }

        // Also resets a previously deleted row: a queued registration means the
        // employee is being enrolled again, so the roster must count them.
        $user->status = 'pending';

        $user->save();
    }

    public function delete(AttendanceDevice $device, int $employeeId): bool
    {
        $hikvision = $this->deviceFor($device);
        if ($hikvision === null) {
            return false;
        }

        $this->queue->queueUserDelete($hikvision, (string) $employeeId);

        // Keep the local roster honest for every caller, not only the purge.
        HikvisionDeviceUser::query()
            ->where('device_id', $hikvision->device_id)
            ->where('employee_no', (string) $employeeId)
            ->update(['status' => 'deleted', 'updated_at' => now()]);

        return true;
    }

    public function query(AttendanceDevice $device): bool
    {
        $hikvision = $this->deviceFor($device);
        if ($hikvision === null) {
            return false;
        }

        $this->queue->queueUserSearch(
            $hikvision,
            0,
            (int) config('hikvision.sync.user_query_limit', 30)
        );

        return true;
    }

    /**
     * Force a full roster re-read from position 0 (the rebuild path).
     *
     * Unlike query(), any user_search already open for this terminal —
     * including a page left mid-sweep — is superseded first, so the rebuild
     * restarts the sweep cleanly instead of stacking a second position-0
     * search behind a stale page. The paginated reply then walks the whole
     * roster; nothing destructive is queued.
     */
    public function queryForced(AttendanceDevice $device): bool
    {
        $hikvision = $this->deviceFor($device);
        if ($hikvision === null) {
            return false;
        }

        $this->queue->queueUserSearchForced(
            $hikvision,
            (int) config('hikvision.sync.user_query_limit', 30)
        );

        return true;
    }

    /**
     * Hikvision can genuinely read its own biometrics back: FDSearch returns
     * the stored face JPEG and FingerPrintUpload returns the stored template.
     * Both are already ingested by HikvisionPersonIngestionService; this only
     * enqueues the queries.
     */
    public function requestBiometrics(AttendanceDevice $device, ?int $employeeId = null): bool
    {
        $hikvision = $this->deviceFor($device);
        if ($hikvision === null) {
            return false;
        }

        $employeeNo = $employeeId !== null && $employeeId > 0 ? (string) $employeeId : null;

        $this->queue->queueFaceSearch($hikvision, $employeeNo ?? '0');

        if ($employeeNo !== null) {
            foreach ([1, 2, 3] as $fingerId) {
                $this->queue->queueFingerprintUpload($hikvision, $employeeNo, $fingerId);
            }
        } else {
            // No single employee: pull the user list first, then a broad
            // fingerprint read for the default finger slot.
            $this->queue->queueUserSearch($hikvision, 0, (int) config('hikvision.sync.user_query_limit', 30));
        }

        return true;
    }

    private function deviceFor(AttendanceDevice $device): ?HikvisionDevice
    {
        return $this->resolver->forAttendanceDevice($device);
    }
}
