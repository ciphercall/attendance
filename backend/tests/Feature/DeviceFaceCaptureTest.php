<?php

namespace Tests\Feature;

use App\Livewire\Devices\DeviceUserSyncPage;
use App\Models\AttendanceDevice;
use App\Models\DeviceUserTemplate;
use App\Models\ErpEmployee;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;
use App\Models\User;
use App\Models\ZktecoDeviceCommand;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A face captured on the operator's PC is an ordinary JPEG, so it can only go to
 * a Hikvision terminal — the ZKTeco encoding is a different, device-bound
 * template. These pin the validation (nothing from a browser is trusted) and the
 * target selection (ZKTeco can never receive the image).
 */
class DeviceFaceCaptureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);

        config([
            'devices.sync.enabled' => true,
            'hikvision.sync.query_after_push' => false,
        ]);
    }

    public function test_a_captured_face_records_the_chosen_terminal_as_its_source(): void
    {
        $employee = $this->employee();
        $device = $this->hikvisionDevice('DS-1');
        $this->hikvisionDevice('DS-2');

        $this->page()->call(
            'saveCapturedFace',
            (int) $employee->erp_employee_id,
            $this->jpegDataUrl(),
            $device->attendance_device_id
        );

        $template = DeviceUserTemplate::query()
            ->where('employee_id', (int) $employee->erp_employee_id)
            ->where('credential_type', 'face')
            ->first();

        $this->assertNotNull($template);
        $this->assertSame('hikvision', $template->vendor);
        $this->assertSame('jpeg', $template->template_format);
        // Provenance is the intended model now, not a null "captured in app".
        $this->assertSame((int) $device->attendance_device_id, (int) $template->source_device_id);
    }

    public function test_the_capture_is_queued_for_same_model_hikvision_devices_only(): void
    {
        $employee = $this->employee();
        $first = $this->hikvisionDevice('DS-1');
        $sameModel = $this->hikvisionDevice('DS-2');
        $otherModel = $this->hikvisionDevice('DS-3', 'DS-K1T341');
        $this->zktecoDevice();

        $this->page()->call(
            'saveCapturedFace',
            (int) $employee->erp_employee_id,
            $this->jpegDataUrl(),
            $first->attendance_device_id
        );

        foreach ([$first, $sameModel] as $device) {
            $this->assertTrue(
                HikvisionDeviceCommand::query()
                    ->where('device_id', $device->device_id)
                    ->where('command_type', 'face_setup')
                    ->exists(),
                'a face_setup should be queued for same-model '.$device->device_id,
            );
        }

        // A JPEG is portable between terminals, not between firmware families.
        $this->assertFalse(
            HikvisionDeviceCommand::query()->where('device_id', $otherModel->device_id)->exists(),
            'a terminal of another model must not receive the face',
        );

        // Structural guarantee: a ZKTeco terminal can never receive a JPEG.
        $this->assertSame(0, ZktecoDeviceCommand::query()->count());
    }

    public function test_a_second_capture_replaces_the_template_and_requeues(): void
    {
        $employee = $this->employee();
        $device = $this->hikvisionDevice('DS-1');

        $page = $this->page();
        $page->call(
            'saveCapturedFace',
            (int) $employee->erp_employee_id,
            $this->jpegDataUrl("\xFF\xD8\xFF\xE0".str_repeat('A', 900)),
            $device->attendance_device_id
        );
        $firstHash = DeviceUserTemplate::query()->where('credential_type', 'face')->sole()->template_hash;

        // Pretend the terminal already took the first upload.
        HikvisionDeviceCommand::query()->where('command_type', 'face_setup')->update(['status' => 'acked']);

        $page->call(
            'saveCapturedFace',
            (int) $employee->erp_employee_id,
            $this->jpegDataUrl(),
            $device->attendance_device_id
        );

        $rows = DeviceUserTemplate::query()->where('credential_type', 'face')->get();
        $this->assertCount(1, $rows, 'a re-capture replaces, it does not accumulate');
        $this->assertNotSame($firstHash, $rows->first()->template_hash);

        // A terminal that already holds a face rejects a second FDSetUp, so the
        // retake must go out as FDModify — not as another create.
        $this->assertSame(
            1,
            HikvisionDeviceCommand::query()
                ->where('command_type', 'face_modify')
                ->where('status', 'pending')
                ->count(),
            'the second capture must replace the face on the terminal',
        );
    }

    public function test_a_payload_that_is_not_a_jpeg_is_refused(): void
    {
        $employee = $this->employee();
        $this->hikvisionDevice('DS-1');

        // Valid base64, valid data-URL shape, but PNG magic bytes.
        $png = 'data:image/jpeg;base64,'.base64_encode("\x89PNG\r\n\x1a\n".str_repeat("\x00", 100));

        $this->page()->call('saveCapturedFace', (int) $employee->erp_employee_id, $png);

        $this->assertSame(0, DeviceUserTemplate::query()->count());
    }

    public function test_malformed_base64_is_refused(): void
    {
        $employee = $this->employee();
        $this->hikvisionDevice('DS-1');

        $this->page()->call('saveCapturedFace', (int) $employee->erp_employee_id, 'data:image/jpeg;base64,!!!not base64!!!');

        $this->assertSame(0, DeviceUserTemplate::query()->count());
    }

    public function test_an_oversized_capture_is_refused(): void
    {
        $employee = $this->employee();
        $this->hikvisionDevice('DS-1');

        // 201 KB of valid JPEG - over the 200 KB terminal limit.
        $huge = "\xFF\xD8\xFF\xE0".str_repeat('A', 201 * 1024);

        $this->page()->call('saveCapturedFace', (int) $employee->erp_employee_id, $this->jpegDataUrl($huge));

        $this->assertSame(0, DeviceUserTemplate::query()->count());
    }

    public function test_the_capture_is_refused_when_no_hikvision_device_is_in_scope(): void
    {
        $employee = $this->employee();
        $this->zktecoDevice();

        $this->page()->call('saveCapturedFace', (int) $employee->erp_employee_id, $this->jpegDataUrl());

        // Nothing stored, nothing queued: a JPEG is useless to a ZKTeco terminal.
        $this->assertSame(0, DeviceUserTemplate::query()->count());
        $this->assertSame(0, ZktecoDeviceCommand::query()->count());
    }

    public function test_the_biometric_panel_offers_a_capture_face_action(): void
    {
        $employee = $this->employee();
        $this->hikvisionDevice('DS-1');

        $this->page()
            ->set('selectedEmployees', [(int) $employee->erp_employee_id])
            ->assertOk()
            ->assertSee('Capture face');
    }

    public function test_an_unknown_model_sends_only_to_the_chosen_terminal(): void
    {
        // Production shape: neither the attendance row nor the Hikvision registry
        // carries a model. A strict same-model rule then refused every capture
        // ("no approved Hikvision terminal is in scope"), so the dialog was a
        // dead end: 0 terminals, nothing queued.
        $employee = $this->employee();
        $chosen = $this->hikvisionDevice('DS-1', '');
        $peer = $this->hikvisionDevice('DS-2', '');

        $this->page()->call(
            'saveCapturedFace',
            (int) $employee->erp_employee_id,
            $this->jpegDataUrl(),
            $chosen->attendance_device_id
        );

        $this->assertDatabaseHas('device_user_templates', [
            'employee_id' => (int) $employee->erp_employee_id,
            'credential_type' => 'face',
            'source_device_id' => (int) $chosen->attendance_device_id,
        ]);

        $this->assertTrue(
            HikvisionDeviceCommand::query()
                ->where('device_id', $chosen->device_id)
                ->where('command_type', 'face_setup')
                ->exists(),
            'the chosen terminal must receive the face even when its model is unknown',
        );

        $this->assertFalse(
            HikvisionDeviceCommand::query()->where('device_id', $peer->device_id)->exists(),
            'an unknown model is not evidence of compatibility, so peers stay excluded',
        );
    }

    public function test_an_unknown_model_dialog_still_reports_one_target(): void
    {
        $employee = $this->employee();
        $chosen = $this->hikvisionDevice('DS-1', '');

        $this->page()
            ->set('selectedEmployees', [(int) $employee->erp_employee_id])
            ->call('startFaceCapture', (int) $employee->erp_employee_id)
            ->assertSee('model unknown')
            ->assertSee('reports no model')
            ->set('faceCaptureDeviceId', $chosen->attendance_device_id)
            ->assertOk();
    }

    public function test_unchecking_all_peers_sends_to_the_chosen_terminal_only(): void
    {
        $employee = $this->employee();
        $chosen = $this->hikvisionDevice('DS-1');
        $peer = $this->hikvisionDevice('DS-2');

        $this->page()->call(
            'saveCapturedFace',
            (int) $employee->erp_employee_id,
            $this->jpegDataUrl(),
            $chosen->attendance_device_id,
            false
        );

        $this->assertTrue(
            HikvisionDeviceCommand::query()
                ->where('device_id', $chosen->device_id)
                ->where('command_type', 'face_setup')
                ->exists(),
        );

        $this->assertFalse(
            HikvisionDeviceCommand::query()->where('device_id', $peer->device_id)->exists(),
            'unchecking "send to all" must leave the same-model peer alone',
        );
    }

    public function test_the_dialog_offers_a_single_click_send_to_all_same_model_terminals(): void
    {
        $employee = $this->employee();
        $this->hikvisionDevice('DS-1');
        $this->hikvisionDevice('DS-2');
        $this->hikvisionDevice('DS-3', 'DS-K1T341');

        $this->page()
            ->set('selectedEmployees', [(int) $employee->erp_employee_id])
            ->call('startFaceCapture', (int) $employee->erp_employee_id)
            ->assertSee('Send to all')
            ->assertSee('terminal(s) of the same model in one go');
    }

    private function jpegDataUrl(?string $binary = null): string
    {
        $binary ??= "\xFF\xD8\xFF\xE0".str_repeat("\x00", 1200)."\xFF\xD9";

        return 'data:image/jpeg;base64,'.base64_encode($binary);
    }

    private function page(): Testable
    {
        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $this->actingAs($user);

        return Livewire::test(DeviceUserSyncPage::class);
    }

    private function employee(int $id = 233): ErpEmployee
    {
        return ErpEmployee::query()->create([
            'erp_employee_id' => $id,
            'emp_id' => 'emp-'.$id,
            'pin' => (string) $id,
            'name' => 'Abdul Karim',
            'employment_status' => ErpEmployee::STATUS_APPROVED,
            'sector_id' => 1,
        ]);
    }

    private function hikvisionDevice(string $deviceId, string $model = 'DS-K1T343EFWX'): HikvisionDevice
    {
        $attendance = AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_sn' => $deviceId,
            'device_identifier' => $deviceId,
            'device_name' => 'Face Terminal '.$deviceId,
            'status' => 'approved',
            'model' => $model !== '' ? $model : null,
        ]);

        return HikvisionDevice::query()->create([
            'attendance_device_id' => $attendance->id,
            'device_id' => $deviceId,
            'serial_no' => $deviceId,
            'model' => $model !== '' ? $model : null,
            'status' => 'approved',
        ]);
    }

    private function zktecoDevice(): AttendanceDevice
    {
        return AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_sn' => 'VGU6251500098',
            'device_identifier' => 'VGU6251500098',
            'device_name' => 'Gate Terminal',
            'status' => 'approved',
            'model' => 'F18',
        ]);
    }
}
