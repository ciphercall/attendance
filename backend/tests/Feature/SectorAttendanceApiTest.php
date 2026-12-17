<?php

namespace Tests\Feature;

use App\Models\AttendanceRequest;
use App\Models\ErpEmployee;
use App\Models\ErpSector;
use App\Models\MobileLocationPing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SectorAttendanceApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['erp.enabled' => false]);
    }

    public function test_sector_attendance_requires_parameters(): void
    {
        $this->getJson('/api/v1/sector-attendance')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['start_date', 'end_date', 'sector_id']);
    }

    public function test_sector_attendance_rejects_unknown_sector(): void
    {
        $this->getJson('/api/v1/sector-attendance?start_date=2026-10-01&end_date=2026-10-06&sector_id=999999')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sector_id']);
    }

    public function test_sector_attendance_rejects_inverted_date_range(): void
    {
        ErpSector::query()->create(['id' => 10, 'name' => 'Sector X']);

        $this->getJson('/api/v1/sector-attendance?start_date=2026-10-06&end_date=2026-10-01&sector_id=10')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['end_date']);
    }

    public function test_sector_attendance_returns_employees_with_in_out_records_without_jwt(): void
    {
        ErpSector::query()->create(['id' => 7, 'name' => 'Layer Farm']);
        ErpEmployee::query()->create([
            'erp_employee_id' => 101,
            'emp_id' => 'E-101',
            'pin' => 101,
            'name' => 'John Doe',
            'sector_id' => 7,
            'designation_name' => 'Supervisor',
            'department_name' => 'Farm',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 101,
            'sector_id' => 7,
            'device_type' => 'android',
            'request_type' => 'self_punch',
            'request_date' => '2026-10-01',
            'requested_in_time' => '2026-10-01 09:02:13',
            'requested_out_time' => '2026-10-01 18:05:44',
            'lat' => 23.8103,
            'lng' => 90.4125,
            'address' => 'Gulshan, Dhaka',
            'status' => 'approved',
        ]);

        $response = $this->getJson('/api/v1/sector-attendance?start_date=2026-10-01&end_date=2026-10-06&sector_id=7');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Sector attendance retrieved successfully.')
            ->assertJsonPath('data.0.employee_id', 101)
            ->assertJsonPath('data.0.emp_id', 'E-101')
            ->assertJsonPath('data.0.name', 'John Doe')
            ->assertJsonPath('data.0.sector_id', 7)
            ->assertJsonPath('data.0.sector_name', 'Layer Farm')
            ->assertJsonPath('data.0.attendance.0.date', '2026-10-01')
            ->assertJsonPath('data.0.attendance.0.attendance_type', 'present')
            ->assertJsonPath('data.0.attendance.0.request_type', 'self_punch')
            ->assertJsonPath('data.0.attendance.0.request_type_label', 'Self Punch')
            ->assertJsonPath('data.0.attendance.0.check_in.time', '2026-10-01 09:02:13')
            ->assertJsonPath('data.0.attendance.0.check_in.lat', 23.8103)
            ->assertJsonPath('data.0.attendance.0.check_in.lng', 90.4125)
            ->assertJsonPath('data.0.attendance.0.check_in.address', 'Gulshan, Dhaka')
            ->assertJsonPath('data.0.attendance.0.check_in.icon', 'login')
            ->assertJsonPath('data.0.attendance.0.check_in.icon_color', '#16a34a')
            ->assertJsonPath('data.0.attendance.0.check_in.attendance_type', 'present')
            ->assertJsonPath('data.0.attendance.0.check_in.request_type', 'self_punch')
            ->assertJsonPath('data.0.attendance.0.check_in.gps_source', 'attendance_row')
            ->assertJsonPath('data.0.attendance.0.check_out.time', '2026-10-01 18:05:44')
            ->assertJsonPath('data.0.attendance.0.check_out.icon', 'logout')
            ->assertJsonPath('data.0.attendance.0.check_out.icon_color', '#dc2626')
            ->assertJsonPath('data.0.attendance.0.check_out.attendance_type', 'present')
            ->assertJsonPath('meta.sector_name', 'Layer Farm')
            ->assertJsonPath('meta.total_employees', 1)
            ->assertJsonPath('meta.total_records', 1);
    }

    public function test_sector_attendance_enriches_machine_punches_with_gps_pings(): void
    {
        ErpSector::query()->create(['id' => 8, 'name' => 'Hatchery']);
        ErpEmployee::query()->create([
            'erp_employee_id' => 202,
            'pin' => 202,
            'name' => 'Jane Smith',
            'sector_id' => 8,
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 202,
            'sector_id' => 8,
            'device_type' => 'zkteco',
            'request_type' => 'zkteco_daily_span',
            'request_date' => '2026-10-02',
            'requested_in_time' => '2026-10-02 09:00:00',
            'requested_out_time' => '2026-10-02 18:00:00',
            'status' => 'approved',
        ]);

        MobileLocationPing::query()->create([
            'employee_id' => 202,
            'lat' => 23.7,
            'lng' => 90.3,
            'address' => 'Hatchery Gate',
            'accuracy_m' => 12.5,
            'captured_at' => '2026-10-02 09:05:00',
        ]);

        MobileLocationPing::query()->create([
            'employee_id' => 202,
            'lat' => 23.71,
            'lng' => 90.31,
            'address' => 'Hatchery Exit',
            'accuracy_m' => 10.2,
            'captured_at' => '2026-10-02 17:58:00',
        ]);

        $response = $this->getJson('/api/v1/sector-attendance?start_date=2026-10-02&end_date=2026-10-02&sector_id=8');

        $response->assertOk()
            ->assertJsonPath('data.0.attendance.0.request_type', 'zkteco_daily_span')
            ->assertJsonPath('data.0.attendance.0.request_type_label', 'ZKTeco Machine')
            ->assertJsonPath('data.0.attendance.0.check_in.gps_source', 'location_ping')
            ->assertJsonPath('data.0.attendance.0.check_in.lat', 23.7)
            ->assertJsonPath('data.0.attendance.0.check_in.lng', 90.3)
            ->assertJsonPath('data.0.attendance.0.check_in.address', 'Hatchery Gate')
            ->assertJsonPath('data.0.attendance.0.check_in.gps_captured_at', '2026-10-02 09:05:00')
            ->assertJsonPath('data.0.attendance.0.check_in.gps_accuracy_m', 12.5)
            ->assertJsonPath('data.0.attendance.0.check_out.gps_source', 'location_ping')
            ->assertJsonPath('data.0.attendance.0.check_out.lat', 23.71)
            ->assertJsonPath('data.0.attendance.0.check_out.lng', 90.31)
            ->assertJsonPath('data.0.attendance.0.check_out.address', 'Hatchery Exit')
            ->assertJsonPath('data.0.attendance.0.check_out.gps_captured_at', '2026-10-02 17:58:00')
            ->assertJsonPath('data.0.attendance.0.check_out.gps_accuracy_m', 10.2)
            ->assertJsonPath('data.0.attendance.0.check_out.time', '2026-10-02 18:00:00');
    }

    public function test_sector_attendance_ignores_distant_gps_pings(): void
    {
        ErpSector::query()->create(['id' => 11, 'name' => 'Off Site']);
        ErpEmployee::query()->create([
            'erp_employee_id' => 404,
            'pin' => 404,
            'name' => 'Far Away',
            'sector_id' => 11,
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 404,
            'sector_id' => 11,
            'device_type' => 'zkteco',
            'request_type' => 'zkteco_daily_span',
            'request_date' => '2026-10-03',
            'requested_in_time' => '2026-10-03 09:00:00',
            'requested_out_time' => '2026-10-03 18:00:00',
            'status' => 'approved',
        ]);

        MobileLocationPing::query()->create([
            'employee_id' => 404,
            'lat' => 23.7,
            'lng' => 90.3,
            'address' => 'Night Shift Home',
            'captured_at' => '2026-10-03 23:30:00',
        ]);

        $response = $this->getJson('/api/v1/sector-attendance?start_date=2026-10-03&end_date=2026-10-03&sector_id=11');

        $response->assertOk()
            ->assertJsonPath('data.0.attendance.0.check_in.lat', null)
            ->assertJsonPath('data.0.attendance.0.check_in.gps_source', null)
            ->assertJsonPath('data.0.attendance.0.check_out.gps_source', null);
    }

    public function test_mirrored_mobile_day_without_coordinates_falls_back_to_nearest_ping(): void
    {
        ErpSector::query()->create(['id' => 12, 'name' => 'Poultry']);
        ErpEmployee::query()->create([
            'erp_employee_id' => 505,
            'pin' => 505,
            'name' => 'Mirrored Day',
            'sector_id' => 12,
        ]);

        // The row a mirror wrote before coordinates travelled with the payload:
        // the day exists here, the phone's fix lives only in the ping table.
        AttendanceRequest::query()->create([
            'employee_id' => 505,
            'sector_id' => 12,
            'device_type' => 'android',
            'request_type' => 'self_punch',
            'request_date' => '2026-10-04',
            'requested_in_time' => '2026-10-04 08:29:00',
            'status' => 'pending',
        ]);

        MobileLocationPing::query()->create([
            'employee_id' => 505,
            'lat' => 23.8231,
            'lng' => 90.4261,
            'address' => 'Uttara, Dhaka',
            'accuracy_m' => 8.4,
            'captured_at' => '2026-10-04 08:31:00',
        ]);

        $response = $this->getJson('/api/v1/sector-attendance?start_date=2026-10-04&end_date=2026-10-04&sector_id=12');

        $response->assertOk()
            ->assertJsonPath('data.0.attendance.0.check_in.lat', 23.8231)
            ->assertJsonPath('data.0.attendance.0.check_in.lng', 90.4261)
            ->assertJsonPath('data.0.attendance.0.check_in.address', 'Uttara, Dhaka')
            ->assertJsonPath('data.0.attendance.0.check_in.gps_source', 'location_ping')
            ->assertJsonPath('data.0.attendance.0.check_in.gps_captured_at', '2026-10-04 08:31:00')
            ->assertJsonPath('data.0.attendance.0.check_in.gps_accuracy_m', 8.4);
    }

    public function test_check_in_and_check_out_render_their_own_coordinates(): void
    {
        ErpSector::query()->create(['id' => 13, 'name' => 'Head Office']);
        ErpEmployee::query()->create([
            'erp_employee_id' => 606,
            'pin' => 606,
            'name' => 'Split Fix',
            'sector_id' => 13,
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 606,
            'sector_id' => 13,
            'device_type' => 'android',
            'request_type' => 'self_punch',
            'request_date' => '2026-11-30',
            'requested_in_time' => '2026-11-30 08:29:00',
            'requested_out_time' => '2026-11-30 18:05:00',
            'lat' => 23.8103,
            'lng' => 90.4125,
            'address' => 'Gulshan, Dhaka',
            'requested_in_lat' => 23.8103,
            'requested_in_lng' => 90.4125,
            'requested_in_address' => 'Gulshan, Dhaka',
            'requested_out_lat' => 23.7465,
            'requested_out_lng' => 90.3760,
            'requested_out_address' => 'Mirpur, Dhaka',
            'status' => 'approved',
        ]);

        $response = $this->getJson('/api/v1/sector-attendance?start_date=2026-11-30&end_date=2026-11-30&sector_id=13');

        $response->assertOk()
            ->assertJsonPath('data.0.attendance.0.check_in.lat', 23.8103)
            ->assertJsonPath('data.0.attendance.0.check_in.lng', 90.4125)
            ->assertJsonPath('data.0.attendance.0.check_in.address', 'Gulshan, Dhaka')
            ->assertJsonPath('data.0.attendance.0.check_out.lat', 23.7465)
            ->assertJsonPath('data.0.attendance.0.check_out.lng', 90.3760)
            ->assertJsonPath('data.0.attendance.0.check_out.address', 'Mirpur, Dhaka');
    }

    public function test_sector_attendance_includes_employees_without_records(): void
    {
        ErpSector::query()->create(['id' => 9, 'name' => 'Empty Sector']);
        ErpEmployee::query()->create([
            'erp_employee_id' => 303,
            'pin' => 303,
            'name' => 'No Records',
            'sector_id' => 9,
        ]);

        $response = $this->getJson('/api/v1/sector-attendance?from=2026-10-01&to=2026-10-06&sector_id=9');

        $response->assertOk()
            ->assertJsonPath('data.0.employee_id', 303)
            ->assertJsonPath('data.0.attendance', [])
            ->assertJsonPath('meta.total_employees', 1)
            ->assertJsonPath('meta.total_records', 0);
    }

    public function test_sector_attendance_only_returns_sector_employees(): void
    {
        ErpSector::query()->create(['id' => 12, 'name' => 'Sector A']);
        ErpSector::query()->create(['id' => 13, 'name' => 'Sector B']);
        ErpEmployee::query()->create([
            'erp_employee_id' => 501,
            'pin' => 501,
            'name' => 'In Sector A',
            'sector_id' => 12,
        ]);
        ErpEmployee::query()->create([
            'erp_employee_id' => 502,
            'pin' => 502,
            'name' => 'In Sector B',
            'sector_id' => 13,
        ]);

        $response = $this->getJson('/api/v1/sector-attendance?start_date=2026-10-01&end_date=2026-10-06&sector_id=12');

        $response->assertOk()
            ->assertJsonPath('meta.total_employees', 1)
            ->assertJsonPath('data.0.employee_id', 501);
    }
}
