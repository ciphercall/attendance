<?php

namespace Tests\Feature;

use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;
use App\Services\Hikvision\HikvisionCommandQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A rejected fingerprint must be retried, not silently dropped.
 *
 * The generic already-exists path reads UserInfo.name, which a fingerprint
 * payload does not carry, so it returned early and the template was never
 * written. These pin the delete-then-set replacement instead.
 */
class HikvisionFingerprintPushTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_ID = 'DS-K1T343-TEST';

    private const EMPLOYEE_NO = '1234';

    private const FINGER_DATA = 'RkFLRS1GSU5HRVJQUklOVC1EQVRB';

    public function test_a_rejected_fingerprint_enqueues_delete_then_set(): void
    {
        $this->device();
        $command = $this->rejectedFingerprintCommand();

        app(HikvisionCommandQueue::class)->applyResults(self::DEVICE_ID, [[
            'UUID' => $command->uuid,
            'status' => 6,
            'code' => 'deviceUserAlreadyExistFingerPrint',
            'errorMsg' => 'Fingerprint already exists.',
        ]]);

        $queued = HikvisionDeviceCommand::query()
            ->where('employee_no', self::EMPLOYEE_NO)
            ->whereIn('status', ['pending'])
            ->get(['id', 'command_type', 'url', 'command_data']);

        $types = $queued->pluck('command_type')->all();
        $this->assertContains('fingerprint_delete', $types);
        $this->assertContains('fingerprint_setup', $types);

        // The delete must be queued before the set so the slot is free.
        $deleteId = $queued->firstWhere('command_type', 'fingerprint_delete')?->id;
        $setId = $queued->where('command_type', 'fingerprint_setup')->last()?->id;
        $this->assertNotNull($deleteId);
        $this->assertNotNull($setId);
        $this->assertLessThan($setId, $deleteId);

        // The replacement carries the same template.
        $set = $queued->where('command_type', 'fingerprint_setup')->last();
        $decoded = json_decode((string) base64_decode((string) $set->command_data, true), true);
        $this->assertSame(self::FINGER_DATA, $decoded['FingerPrintCfg']['fingerData'] ?? null);
    }

    public function test_a_rejected_fingerprint_does_not_enqueue_a_person_modify(): void
    {
        $this->device();
        $command = $this->rejectedFingerprintCommand();

        app(HikvisionCommandQueue::class)->applyResults(self::DEVICE_ID, [[
            'UUID' => $command->uuid,
            'status' => 6,
            'code' => 'deviceUserAlreadyExistFingerPrint',
            'errorMsg' => 'Fingerprint already exists.',
        ]]);

        $this->assertSame(
            0,
            HikvisionDeviceCommand::query()->where('url', 'like', '%UserInfo/Modify%')->count(),
            'A fingerprint rejection must not be mistaken for a person record conflict.'
        );
    }

    public function test_a_fingerprint_payload_without_a_template_enqueues_nothing(): void
    {
        $this->device();

        $command = HikvisionDeviceCommand::query()->create([
            'device_id' => self::DEVICE_ID,
            'employee_no' => self::EMPLOYEE_NO,
            'command_type' => 'fingerprint_setup',
            'uuid' => 'uuid-empty-template',
            'url' => 'POST /ISAPI/AccessControl/FingerPrint/SetUp?format=json',
            'data_format' => 'json',
            'command_data' => base64_encode((string) json_encode([
                'FingerPrintCfg' => [
                    'employeeNo' => self::EMPLOYEE_NO,
                    'fingerPrintID' => 1,
                    'fingerData' => '',
                ],
            ])),
            'status' => 'sent',
            'sent_at' => now(),
        ]);

        app(HikvisionCommandQueue::class)->applyResults(self::DEVICE_ID, [[
            'UUID' => $command->uuid,
            'status' => 6,
            'code' => 'deviceUserAlreadyExistFingerPrint',
            'errorMsg' => 'Fingerprint already exists.',
        ]]);

        $this->assertSame(
            0,
            HikvisionDeviceCommand::query()
                ->whereIn('status', ['pending'])
                ->whereIn('command_type', ['fingerprint_setup', 'fingerprint_delete'])
                ->count(),
            'Never re-queue a set with an empty template: the device accepts the shape and stores nothing.'
        );
    }

    public function test_a_redelivered_ack_does_not_stack_a_second_replacement(): void
    {
        $this->device();
        $command = $this->rejectedFingerprintCommand();

        $result = [[
            'UUID' => $command->uuid,
            'status' => 6,
            'code' => 'deviceUserAlreadyExistFingerPrint',
            'errorMsg' => 'Fingerprint already exists.',
        ]];

        $queue = app(HikvisionCommandQueue::class);
        $queue->applyResults(self::DEVICE_ID, $result);
        $queue->applyResults(self::DEVICE_ID, $result);

        $this->assertSame(
            1,
            HikvisionDeviceCommand::query()
                ->whereIn('status', ['pending'])
                ->where('url', 'like', '%AccessControl/FingerPrint/Delete%')
                ->count()
        );
    }

    private function rejectedFingerprintCommand(): HikvisionDeviceCommand
    {
        return HikvisionDeviceCommand::query()->create([
            'device_id' => self::DEVICE_ID,
            'employee_no' => self::EMPLOYEE_NO,
            'command_type' => 'fingerprint_setup',
            'uuid' => 'uuid-fingerprint-1',
            'url' => 'POST /ISAPI/AccessControl/FingerPrint/SetUp?format=json',
            'data_format' => 'json',
            'command_data' => base64_encode((string) json_encode([
                'FingerPrintCfg' => [
                    'employeeNo' => self::EMPLOYEE_NO,
                    'enableCardReader' => [1],
                    'fingerPrintID' => 1,
                    'deleteFingerPrint' => false,
                    'fingerType' => 'normalFP',
                    'fingerData' => self::FINGER_DATA,
                ],
            ])),
            'status' => 'sent',
            'sent_at' => now(),
        ]);
    }

    private function device(): HikvisionDevice
    {
        return HikvisionDevice::query()->create([
            'device_id' => self::DEVICE_ID,
            'serial_no' => 'GR0000001',
            'model' => 'DS-K1T343EFWX',
            'status' => 'approved',
            'last_seen_at' => now(),
        ]);
    }
}
