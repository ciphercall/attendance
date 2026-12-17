<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\AttendanceRequest;
use App\Models\ErpEmployee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MobileAttendanceApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'erp.enabled' => false,
            // The mirror is a separate concern; keep this suite off the network.
            'integration.service_token' => '',
            'integration.hrm_base_url' => '',
        ]);
    }

    public function test_mobile_attendance_list_requires_employee_id(): void
    {
        $this->getJson('/api/v1/mobile/attendance-requests')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['employee_id']);
    }

    public function test_mobile_attendance_list_returns_camel_case_records(): void
    {
        AttendanceRequest::query()->create([
            'employee_id' => 42,
            'device_type' => 'android',
            'request_date' => '2026-07-01',
            'request_type' => 'self_punch',
            'requested_in_time' => '2026-07-01 09:00:00',
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'workflow_stage' => 'Requested',
            'address' => 'Dhaka',
        ]);

        $response = $this->getJson('/api/v1/mobile/attendance-requests?employee_id=42&limit=10');

        $response->assertOk()
            ->assertJsonPath('message', 'Attendance requests fetched successfully.')
            ->assertJsonPath('records.0.attDate', '2026-07-01')
            ->assertJsonPath('records.0.status', 'requested')
            ->assertJsonPath('records.0.deviceType', 'android')
            ->assertJsonPath('records.0.address', 'Dhaka');
    }

    public function test_mobile_attendance_store_check_in_without_jwt(): void
    {
        $response = $this->postJson('/api/v1/mobile/attendance-requests', [
            'employee_id' => 99,
            'direction' => 'in',
            'requestedInTime' => '2026-07-01 09:15:00',
            'lat' => 23.8103,
            'lng' => 90.4125,
            'address' => 'Gulshan, Dhaka',
            'requestType' => 'self_punch',
            'deviceIdentifier' => 'android-test-device-99',
            'deviceName' => 'Android Attendance App',
            'deviceModel' => 'Android 14',
            'deviceVendor' => 'Android',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('request.deviceType', 'android')
            ->assertJsonPath('request.status', 'requested');

        $this->assertDatabaseHas('new_attendance_requests', [
            'employee_id' => 99,
            'device_type' => 'android',
            'request_type' => 'self_punch',
            'address' => 'Gulshan, Dhaka',
        ]);

        $this->assertDatabaseHas('new_attendance_devices', [
            'device_type' => 'android',
            'device_identifier' => 'android-test-device-99',
            'status' => 'pending',
        ]);
    }

    public function test_mobile_attendance_store_check_out_updates_same_daily_row(): void
    {
        AttendanceRequest::query()->create([
            'employee_id' => 77,
            'device_type' => 'android',
            'request_date' => now()->toDateString(),
            'request_type' => 'self_punch',
            'requested_in_time' => now()->setTime(9, 0),
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'workflow_stage' => 'Requested',
        ]);

        $this->postJson('/api/v1/mobile/attendance-requests', [
            'employee_id' => 77,
            'direction' => 'out',
            'requestedOutTime' => now()->setTime(18, 0)->toDateTimeString(),
            'deviceIdentifier' => 'android-test-device-77',
        ])->assertCreated();

        $this->assertSame(1, AttendanceRequest::query()->where('employee_id', 77)->count());

        $request = AttendanceRequest::query()->where('employee_id', 77)->first();
        $this->assertNotNull($request->requested_in_time);
        $this->assertNotNull($request->requested_out_time);
    }

    public function test_mobile_attendance_keeps_an_out_written_by_another_source(): void
    {
        // A stored out is another writer's value until this punch replaces it: an
        // android check-in must not null a terminal's out, even when the two are
        // chronologically impossible.
        $request = AttendanceRequest::query()->create([
            'employee_id' => 55,
            'device_type' => 'android',
            'request_date' => now()->toDateString(),
            'request_type' => 'self_punch',
            'requested_in_time' => now()->setTime(18, 0),
            'requested_out_time' => now()->setTime(8, 0),
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'workflow_stage' => 'Requested',
        ]);

        $this->postJson('/api/v1/mobile/attendance-requests', [
            'employee_id' => 55,
            'direction' => 'in',
            'requestedInTime' => now()->setTime(9, 0)->toDateTimeString(),
            'deviceIdentifier' => 'android-test-device-55',
        ])->assertCreated()
            ->assertJsonPath('effective.status', 'recorded')
            ->assertJsonPath('effective.warnings.0', fn ($value) => is_string($value) && $value !== '');

        $request->refresh();
        $this->assertSame('09:00', $request->requested_in_time?->format('H:i'));
        $this->assertNotNull($request->requested_out_time, 'Another writer\'s out is never nulled here.');
    }

    public function test_mobile_attendance_list_filters_by_att_date(): void
    {
        AttendanceRequest::query()->create([
            'employee_id' => 42,
            'device_type' => 'android',
            'request_date' => '2026-07-01',
            'request_type' => 'self_punch',
            'requested_in_time' => '2026-07-01 09:00:00',
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'workflow_stage' => 'Requested',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 42,
            'device_type' => 'android',
            'request_date' => '2026-07-02',
            'request_type' => 'self_punch',
            'requested_in_time' => '2026-07-02 09:00:00',
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'workflow_stage' => 'Requested',
        ]);

        $this->getJson('/api/v1/mobile/attendance-requests?employee_id=42&attDate=2026-07-01')
            ->assertOk()
            ->assertJsonCount(1, 'records')
            ->assertJsonPath('records.0.attDate', '2026-07-01');
    }

    public function test_mobile_attendance_store_aligns_request_date_to_punch_day(): void
    {
        $this->postJson('/api/v1/mobile/attendance-requests', [
            'employee_id' => 88,
            'direction' => 'in',
            'attDate' => '2026-07-01',
            'requestedInTime' => '2026-07-02 09:15:00',
            'deviceIdentifier' => 'android-test-device-88',
        ])->assertCreated();

        $row = AttendanceRequest::query()->where('employee_id', 88)->first();

        $this->assertNotNull($row);
        $this->assertSame(
            '2026-07-02',
            $row->request_date?->format('Y-m-d'),
            'The stored day must follow the punch, not the client attDate.'
        );
        $this->assertSame('09:15', $row->requested_in_time?->format('H:i'));
    }

    public function test_mobile_attendance_list_returns_the_single_day_row(): void
    {
        // One row per employee/day is enforced by a unique index, so the API
        // contract is one record per date carrying the machine's in/out.
        AttendanceRequest::query()->create([
            'employee_id' => 1904,
            'device_type' => 'zkteco',
            'request_date' => '2026-08-11',
            'request_type' => 'zkteco_daily_span',
            'requested_in_time' => '2026-08-11 10:28:00',
            'requested_out_time' => '2026-08-11 16:00:00',
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'workflow_stage' => 'Requested',
        ]);

        $this->getJson('/api/v1/mobile/attendance-requests?employee_id=1904&attDate=2026-08-11')
            ->assertOk()
            ->assertJsonCount(1, 'records')
            ->assertJsonPath('records.0.requestedInTime', '2026-08-11 10:28:00')
            ->assertJsonPath('records.0.requestedOutTime', '2026-08-11 16:00:00')
            ->assertJsonPath('records.0.deviceType', 'zkteco');
    }

    public function test_mobile_android_checkout_extends_existing_machine_out(): void
    {
        $in = now()->subMinutes(40);
        $machineOut = now()->subMinutes(30);
        $newOut = now()->subMinutes(10);

        AttendanceRequest::query()->create([
            'employee_id' => 1905,
            'device_type' => 'zkteco',
            'request_date' => $in->toDateString(),
            'request_type' => 'zkteco_daily_span',
            'requested_in_time' => $in,
            'requested_out_time' => $machineOut,
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'workflow_stage' => 'Requested',
        ]);

        $this->postJson('/api/v1/mobile/attendance-requests', [
            'employee_id' => 1905,
            'direction' => 'out',
            'requestedOutTime' => $newOut->toDateTimeString(),
            'deviceIdentifier' => 'android-test-device-1905',
        ])->assertCreated();

        $request = AttendanceRequest::query()->where('employee_id', 1905)->first();

        $this->assertSame($newOut->format('Y-m-d H:i:s'), $request->requested_out_time?->format('Y-m-d H:i:s'));
        $this->assertSame($in->format('Y-m-d H:i:s'), $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertSame('mixed', $request->device_type);
    }

    public function test_a_future_client_out_punch_is_clamped_to_server_time(): void
    {
        $in = now()->subHour();

        AttendanceRequest::query()->create([
            'employee_id' => 1906,
            'device_type' => 'zkteco',
            'request_date' => $in->toDateString(),
            'request_type' => 'zkteco_daily_span',
            'requested_in_time' => $in,
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'workflow_stage' => 'Requested',
        ]);

        $this->postJson('/api/v1/mobile/attendance-requests', [
            'employee_id' => 1906,
            'direction' => 'out',
            'requestedOutTime' => now()->addHours(2)->toDateTimeString(),
            'deviceIdentifier' => 'android-test-device-1906',
        ])->assertCreated();

        $request = AttendanceRequest::query()->where('employee_id', 1906)->first();

        $this->assertNotNull($request->requested_out_time);
        $this->assertTrue(
            $request->requested_out_time->lte(now()->addMinute()),
            'A client stamp in the future must not become the stored punch time.'
        );
    }

    public function test_a_removed_android_device_is_restored_by_the_next_punch(): void
    {
        $in = now()->subMinutes(20);

        $punch = fn () => $this->postJson('/api/v1/mobile/attendance-requests', [
            'employee_id' => 1908,
            'direction' => 'in',
            'requestedInTime' => $in->toDateTimeString(),
            'deviceIdentifier' => 'android-test-device-1908',
        ])->assertCreated();

        $punch();
        $device = AttendanceDevice::query()->where('device_identifier', 'android-test-device-1908')->firstOrFail();
        $originalId = (int) $device->id;

        // The Attendance Devices page removes a device through the lifecycle
        // service, which soft-deletes the registry row.
        app(\App\Services\Devices\DeviceLifecycleService::class)->remove($device);
        $this->assertSoftDeleted('new_attendance_devices', ['id' => $originalId]);

        $punch();

        $restored = AttendanceDevice::query()->where('device_identifier', 'android-test-device-1908')->first();

        $this->assertNotNull($restored, 'The next punch must re-register the device.');
        $this->assertSame($originalId, (int) $restored->id, 'Re-registration restores the same registry row.');
        $this->assertSame('pending', $restored->status, 'A restored device waits for approval again.');

        $row = AttendanceRequest::query()->where('employee_id', 1908)->firstOrFail();
        $this->assertSame($in->format('Y-m-d H:i:s'), $row->requested_in_time?->format('Y-m-d H:i:s'));
    }

    public function test_a_mobile_punch_inherits_the_employee_sector_from_local_master(): void
    {
        ErpEmployee::query()->create([
            'erp_employee_id' => 1907,
            'emp_id' => 'emp-1907',
            'pin' => 1907,
            'name' => 'Mobile Employee',
            'sector_id' => 9,
        ]);

        $this->postJson('/api/v1/mobile/attendance-requests', [
            'employee_id' => 1907,
            'direction' => 'in',
            'requestedInTime' => now()->subMinutes(10)->toDateTimeString(),
            'deviceIdentifier' => 'android-test-device-1907',
        ])->assertCreated();

        $request = AttendanceRequest::query()->where('employee_id', 1907)->first();

        $this->assertSame(9, (int) $request->sector_id, 'The row belongs to the employee sector.');
        $this->assertSame(9, (int) $request->device_sector_id, 'The device sector is recorded as provenance.');
    }

    public function test_an_out_only_punch_on_a_fresh_day_records_in_and_out(): void
    {
        $out = now()->subMinutes(5);

        $this->postJson('/api/v1/mobile/attendance-requests', [
            'employee_id' => 1910,
            'direction' => 'out',
            'requestedOutTime' => $out->toDateTimeString(),
            'deviceIdentifier' => 'android-test-device-1910',
        ])->assertCreated()
            ->assertJsonPath('effective.status', 'recorded')
            ->assertJsonPath('effective.timeAdjusted', false)
            ->assertJsonPath('effective.outTime', $out->format('Y-m-d H:i:s'));

        $request = AttendanceRequest::query()->where('employee_id', 1910)->firstOrFail();

        $this->assertSame(
            $out->format('Y-m-d H:i:s'),
            $request->requested_in_time?->format('Y-m-d H:i:s'),
            'An out-only day is opened by the same punch.'
        );
        $this->assertSame($out->format('Y-m-d H:i:s'), $request->requested_out_time?->format('Y-m-d H:i:s'));
    }

    public function test_a_future_stamp_is_stored_with_time_adjusted_and_not_dropped(): void
    {
        $in = now()->subHour();

        AttendanceRequest::query()->create([
            'employee_id' => 1911,
            'device_type' => 'zkteco',
            'request_date' => $in->toDateString(),
            'request_type' => 'zkteco_daily_span',
            'requested_in_time' => $in,
            'status' => 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'workflow_stage' => 'Requested',
        ]);

        $this->postJson('/api/v1/mobile/attendance-requests', [
            'employee_id' => 1911,
            'direction' => 'out',
            'requestedOutTime' => now()->addHours(3)->toDateTimeString(),
            'deviceIdentifier' => 'android-test-device-1911',
        ])->assertCreated()
            ->assertJsonPath('effective.status', 'adjusted')
            ->assertJsonPath('effective.timeAdjusted', true);

        $request = AttendanceRequest::query()->where('employee_id', 1911)->firstOrFail();

        $this->assertNotNull($request->requested_out_time, 'The clamped punch is stored, not dropped.');
        $this->assertTrue($request->requested_out_time->lte(now()->addMinute()));
    }

    public function test_a_pending_android_device_still_writes_and_its_row_is_eligible(): void
    {
        $this->postJson('/api/v1/mobile/attendance-requests', [
            'employee_id' => 1912,
            'direction' => 'in',
            'requestedInTime' => now()->subMinutes(15)->toDateTimeString(),
            'deviceIdentifier' => 'android-test-device-1912',
        ])->assertCreated();

        $device = AttendanceDevice::query()->where('device_identifier', 'android-test-device-1912')->firstOrFail();
        $this->assertSame('pending', $device->status);

        $request = AttendanceRequest::query()->where('employee_id', 1912)->firstOrFail();
        $request->update(['supervisor_status' => 'approved', 'workflow_stage' => 'Awaiting HR']);

        // Android device approval is not mandatory: only a rejected device blocks.
        $this->postJson("/api/v1/attendance-requests/{$request->id}/hr-decision", [
            'decision' => 'approved',
        ])->assertOk()->assertJsonPath('data.status', 'approved');
    }
}
