<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\AttendanceRequest;
use App\Models\ErpEmployee;
use App\Models\HikvisionAccessEvent;
use App\Models\HikvisionDevice;
use App\Services\Hikvision\HikvisionEventIngestionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class HikvisionAttendanceIngestionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    /**
     * An approved Hikvision device linked to an approved attendance device with a sector.
     */
    private function approvedDevice(string $deviceId = 'GR9698632', int $sectorId = 1): HikvisionDevice
    {
        $this->employee();

        $attendance = AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_identifier' => $deviceId,
            'device_sn' => $deviceId,
            'device_name' => 'Hikvision MinMoe',
            'status' => 'approved',
            'sector_id' => $sectorId,
        ]);

        return HikvisionDevice::query()->create([
            'device_id' => $deviceId,
            'attendance_device_id' => $attendance->id,
            'status' => 'registered',
        ]);
    }

    private function unapprovedDevice(string $deviceId = 'GR9698632'): HikvisionDevice
    {
        $this->employee();

        return HikvisionDevice::query()->create([
            'device_id' => $deviceId,
            'status' => 'pending',
        ]);
    }

    private function employee(int $id = 1904): ErpEmployee
    {
        return ErpEmployee::query()->firstOrCreate(
            ['erp_employee_id' => $id],
            ['emp_id' => 'emp-'.$id, 'pin' => $id, 'name' => 'Employee '.$id, 'sector_id' => 1]
        );
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function punch(HikvisionDevice $device, array $event, ?Carbon $recordedAt = null): ?HikvisionAccessEvent
    {
        $payload = array_merge([
            'eventType' => 'AccessControllerEvent',
            'AccessControllerEvent' => array_merge([
                'majorEventType' => 5,
                'subEventType' => 75,
                'employeeNoString' => '1904',
                'serialNo' => 1,
                'doorNo' => 1,
            ], $event),
        ], ['dateTime' => $event['dateTime'] ?? now()->toIso8601String()]);

        unset($payload['AccessControllerEvent']['dateTime']);

        return app(HikvisionEventIngestionService::class)
            ->ingestPayload($device, $payload, null, $recordedAt);
    }

    public function test_an_access_punch_creates_a_hikvision_daily_span_request(): void
    {
        $device = $this->approvedDevice();

        $this->punch($device, [
            'dateTime' => '2026-11-11T09:15:00+06:00',
            'attendanceStatus' => 'checkIn',
        ]);

        $row = AttendanceRequest::query()->where('employee_id', 1904)->first();

        $this->assertNotNull($row, 'A Hikvision punch must create an attendance request.');
        $this->assertSame('hikvision', $row->device_type);
        $this->assertSame('hikvision_daily_span', $row->request_type);
        $this->assertSame('2026-11-11', Carbon::parse($row->request_date)->toDateString());
        $this->assertNotNull($row->requested_in_time);
        $this->assertNull($row->requested_out_time);
        $this->assertSame(1, (int) $row->sector_id);
    }

    public function test_a_second_punch_the_same_day_extends_out_and_keeps_one_row(): void
    {
        $device = $this->approvedDevice();

        $this->punch($device, [
            'dateTime' => '2026-11-11T09:15:00+06:00',
            'attendanceStatus' => 'checkIn',
        ]);

        $this->punch($device, [
            'dateTime' => '2026-11-11T18:30:00+06:00',
            'attendanceStatus' => 'checkOut',
            'serialNo' => 2,
        ]);

        $rows = AttendanceRequest::query()->where('employee_id', 1904)->get();

        $this->assertCount(1, $rows, 'A single (employee, date) row must be preserved.');
        $this->assertNotNull($rows[0]->requested_out_time);
        $this->assertSame(
            '18:30',
            Carbon::parse($rows[0]->requested_out_time)->format('H:i')
        );
    }

    public function test_a_hikvision_punch_on_a_zkteco_day_becomes_mixed_and_keeps_the_machine_in(): void
    {
        $device = $this->approvedDevice();

        $existing = AttendanceRequest::query()->create([
            'employee_id' => 1904,
            'request_date' => '2026-11-11',
            'request_type' => 'zkteco_daily_span',
            'device_type' => 'zkteco',
            'device_identifier' => 'VGU6251500098',
            'workflow_stage' => 'Requested',
            'status' => 'pending',
            'requested_in_time' => '2026-11-11 08:00:00',
        ]);

        $this->punch($device, [
            'dateTime' => '2026-11-11T18:30:00+06:00',
            'attendanceStatus' => 'checkOut',
        ]);

        $row = $existing->fresh();

        $this->assertSame('mixed', $row->device_type);
        $this->assertSame(
            '08:00',
            Carbon::parse($row->requested_in_time)->format('H:i'),
            'The ZKTeco check-in must survive the Hikvision punch.'
        );
        $this->assertSame('18:30', Carbon::parse($row->requested_out_time)->format('H:i'));
    }

    public function test_an_out_only_punch_records_the_first_punch_as_the_arrival(): void
    {
        $device = $this->approvedDevice();

        $this->punch($device, [
            'dateTime' => '2026-11-11T18:30:00+06:00',
            'attendanceStatus' => 'checkOut',
        ]);

        $row = AttendanceRequest::query()->where('employee_id', 1904)->first();

        $this->assertNotNull($row, 'A mapped, approved punch must not be discarded.');
        $this->assertSame('18:30', Carbon::parse($row->requested_in_time)->format('H:i'));
        $this->assertNull($row->requested_out_time);
        $this->assertSame('hikvision', $row->device_type);
    }

    public function test_a_zkteco_out_only_punch_still_does_not_invent_a_day(): void
    {
        app(\App\Services\AttendanceRequestWorkflowService::class)->recordVendorAccessEvent(
            'VGU6251500098',
            1904,
            Carbon::parse('2026-11-11 18:30:00', config('app.timezone')),
            1,
            'rtlog',
            'zkteco',
        );

        $this->assertSame(
            0,
            AttendanceRequest::query()->where('employee_id', 1904)->count(),
            'ZKTeco keeps its existing out-only rule; only Hikvision promotes it.'
        );
    }

    public function test_an_event_without_an_employee_number_is_logged_and_skipped(): void
    {
        Log::spy();

        $device = $this->approvedDevice();

        $this->punch($device, [
            'dateTime' => '2026-11-11T09:15:00+06:00',
            'employeeNoString' => '',
            'majorEventType' => 2,
            'subEventType' => 1024,
            'inductiveEventType' => 'authenticated',
        ]);

        $this->assertSame(0, AttendanceRequest::query()->count());

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $channel, array $context): bool => $channel === 'hikvision.event_skipped'
                && ($context['reason'] ?? null) === 'no_employee')
            ->once();
    }

    public function test_an_unapproved_device_stores_the_event_but_writes_no_attendance(): void
    {
        Log::spy();

        $device = $this->unapprovedDevice();

        $event = $this->punch($device, [
            'dateTime' => '2026-11-11T09:15:00+06:00',
            'attendanceStatus' => 'checkIn',
        ]);

        $this->assertNotNull($event, 'The event must still be stored for audit.');
        $this->assertSame(0, AttendanceRequest::query()->count());

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $channel, array $context): bool => $channel === 'hikvision.event_skipped'
                && ($context['reason'] ?? null) === 'device_not_approved')
            ->once();
    }

    public function test_a_device_clock_ahead_of_the_receive_day_is_shifted_not_dropped(): void
    {
        $device = $this->approvedDevice();

        // Terminal clock a day ahead of the server: without the clamp this punch
        // would be discarded as "in the future" and lost silently.
        $recordedAt = Carbon::parse('2026-11-11 18:20:00', config('app.timezone'));

        $this->punch($device, [
            'dateTime' => '2026-11-12T09:15:00+06:00',
            'attendanceStatus' => 'checkIn',
        ], $recordedAt);

        $row = AttendanceRequest::query()->where('employee_id', 1904)->first();

        $this->assertNotNull($row, 'A slightly-ahead terminal clock must not lose the punch.');
        $this->assertSame(
            '2026-11-11',
            Carbon::parse($row->request_date)->toDateString(),
            'The punch must be shifted back to the receive day.'
        );
        $this->assertSame(
            '09:15',
            Carbon::parse($row->requested_in_time)->format('H:i'),
            'The device HH:MM must be preserved by the shift.'
        );

        $event = HikvisionAccessEvent::query()->where('employee_id', 1904)->first();
        $this->assertNotNull($event);
        $this->assertArrayHasKey(
            'device_time_raw',
            (array) $event->payload,
            'The original device stamp must be kept for audit.'
        );
    }

    public function test_a_hikvision_out_punch_extends_a_zkteco_owned_day_row(): void
    {
        $device = $this->approvedDevice();

        AttendanceRequest::query()->create([
            'employee_id' => 1904,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'device_identifier' => 'VGU6251500098',
            'request_type' => 'zkteco_daily_span',
            'request_date' => '2026-11-11',
            'requested_in_time' => '2026-11-11 10:56:00',
            'time_source' => 'terminal',
            'status' => 'pending',
        ]);

        $this->punch($device, [
            'dateTime' => '2026-11-11T14:00:20+06:00',
            'attendanceStatus' => 'checkOut',
        ]);

        $row = AttendanceRequest::query()->where('employee_id', 1904)->firstOrFail();

        $this->assertNotNull($row->requested_out_time, 'The Hikvision out punch must extend the ZKTeco day row.');
        $this->assertSame('14:00', Carbon::parse($row->requested_out_time)->format('H:i'));
        $this->assertSame('mixed', $row->device_type);
        $this->assertSame('GR9698632', $row->device_identifier);
    }

    public function test_the_repair_job_heals_a_hikvision_out_onto_a_zkteco_day_row(): void
    {
        $device = $this->approvedDevice();

        $row = AttendanceRequest::query()->create([
            'employee_id' => 1904,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'device_identifier' => 'VGU6251500098',
            'request_type' => 'zkteco_daily_span',
            'request_date' => '2026-11-11',
            'requested_in_time' => '2026-11-11 10:56:00',
            'time_source' => 'terminal',
            'status' => 'pending',
        ]);

        $this->punch($device, [
            'dateTime' => '2026-11-11T14:00:20+06:00',
            'attendanceStatus' => 'checkOut',
        ]);

        // Reproduce the production symptom: the event is stored, the day row
        // still has no out (the live write did not reach it).
        AttendanceRequest::query()->whereKey($row->id)->update([
            'requested_out_time' => null,
            'device_type' => 'zkteco',
            'device_identifier' => 'VGU6251500098',
        ]);

        $stats = app(\App\Services\Hikvision\HikvisionAttendanceRepairService::class)
            ->repairDays(14, false, 1904);

        $this->assertSame(1, $stats['updated'], 'The ZKTeco-owned row must be scanned and repaired.');
        $row->refresh();
        $this->assertSame('14:00', Carbon::parse($row->requested_out_time)->format('H:i'));
        $this->assertSame('mixed', $row->device_type, 'A repaired cross-vendor day must be marked mixed.');
    }

    public function test_a_cross_sector_punch_belongs_to_the_employee_sector(): void
    {
        // Terminal physically sits in sector 2; the employee belongs to sector 1.
        $device = $this->approvedDevice('GR0002', 2);

        $this->punch($device, [
            'dateTime' => '2026-11-11T09:15:00+06:00',
            'attendanceStatus' => 'checkIn',
        ]);

        $row = AttendanceRequest::query()->where('employee_id', 1904)->first();

        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row->sector_id, 'Attendance must belong to the employee sector.');
        $this->assertSame(2, (int) $row->device_sector_id, 'The punching terminal sector is kept as provenance.');
    }

    public function test_a_punch_a_few_minutes_ahead_of_the_receive_instant_is_still_judged_by_server_time(): void
    {
        $device = $this->approvedDevice();
        $recordedAt = Carbon::parse('2026-11-11 09:15:00', config('app.timezone'));

        // The receive instant stays authoritative: a stamp more than the shared
        // window ahead is not silently trusted.
        $event = $this->punch($device, [
            'dateTime' => '2026-11-11T09:18:00+06:00',
            'attendanceStatus' => 'checkIn',
        ], $recordedAt);

        $this->assertSame('rejected_time', $event->skip_reason);
        $this->assertSame(0, AttendanceRequest::query()->count());
    }

    public function test_a_future_dated_punch_is_rejected_with_a_visible_reason(): void
    {
        $device = $this->approvedDevice();

        $event = $this->punch($device, [
            'dateTime' => now()->addHours(6)->toIso8601String(),
            'attendanceStatus' => 'checkIn',
        ]);

        $this->assertSame('rejected_time', $event->skip_reason, 'A silent drop is no longer possible.');
        $this->assertSame(0, AttendanceRequest::query()->count());
    }

    public function test_a_numeric_employee_that_is_not_in_the_erp_master_writes_no_attendance(): void
    {
        $device = $this->approvedDevice();

        $event = $this->punch($device, [
            'employeeNoString' => '9999',
            'dateTime' => '2026-11-11T09:15:00+06:00',
            'attendanceStatus' => 'checkIn',
        ]);

        $this->assertNotNull($event, 'The event is still stored for audit.');
        $this->assertNull($event->employee_id, 'A free-form terminal number must not be trusted as an ERP id.');
        $this->assertSame('no_employee', $event->skip_reason);
        $this->assertSame(0, AttendanceRequest::query()->count());
    }

    public function test_a_terminal_number_matching_an_employee_pin_is_resolved_by_pin(): void
    {
        $device = $this->approvedDevice();

        ErpEmployee::query()->create([
            'erp_employee_id' => 500,
            'emp_id' => 'emp-500',
            'pin' => 4242,
            'name' => 'Pin Matched',
            'sector_id' => 1,
        ]);

        $event = $this->punch($device, [
            'employeeNoString' => '4242',
            'dateTime' => '2026-11-11T09:15:00+06:00',
            'attendanceStatus' => 'checkIn',
        ]);

        $this->assertSame(500, $event->employee_id);
        $this->assertSame('pin', $event->mapping_source);

        $row = AttendanceRequest::query()->where('employee_id', 500)->first();
        $this->assertNotNull($row, 'A PIN-matched punch must write attendance for the real employee.');
    }

    public function test_a_punch_skipped_for_an_unapproved_device_is_recorded_after_approval(): void
    {
        $this->employee();

        $attendance = AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_identifier' => 'GR0001',
            'device_sn' => 'GR0001',
            'status' => 'pending',
            'sector_id' => 0,
        ]);

        $device = HikvisionDevice::query()->create([
            'device_id' => 'GR0001',
            'attendance_device_id' => $attendance->id,
            'status' => 'registered',
        ]);

        $stamp = ['employeeNoString' => '1904', 'dateTime' => '2026-11-11T09:15:00+06:00', 'attendanceStatus' => 'checkIn'];

        $first = $this->punch($device, $stamp);
        $this->assertSame('device_not_approved', $first->skip_reason);
        $this->assertSame(0, AttendanceRequest::query()->count());

        $attendance->update(['status' => 'approved', 'sector_id' => 1]);

        // The device never resends the punch, so the next delivery of the same
        // item must re-evaluate it now that the gate is open.
        $this->punch($device, $stamp);

        $this->assertSame(1, AttendanceRequest::query()->where('employee_id', 1904)->count());
        $this->assertNull($first->fresh()->skip_reason);
    }
}
