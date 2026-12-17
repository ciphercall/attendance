<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\AttendanceRequest;
use App\Services\Attendance\AttendanceRequestGridPresenter;
use App\Services\Erp\ErpApiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ZktecoRepairAttendanceEnrichmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_repair_enrich_backfills_null_sector_and_does_not_overwrite(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
            'erp.timeout' => 15,
            'zkteco.attendance_repair.enrich_enabled' => true,
            'zkteco.attendance_repair.enrich_max_pins_per_run' => 150,
            'zkteco.attendance_repair.master_sync_enabled' => false,
        ]);

        AttendanceDevice::query()->create([
            'device_sn' => 'SN-ENRICH-1',
            'device_identifier' => 'SN-ENRICH-1',
            'device_name' => 'Gate',
            'device_type' => 'zkteco',
            'sector_id' => 7,
            'status' => 'approved',
        ]);

        $nullSector = AttendanceRequest::query()->create([
            'employee_id' => 4501,
            'sector_id' => null,
            'device_type' => 'zkteco',
            'device_identifier' => 'SN-ENRICH-1',
            'request_date' => now()->toDateString(),
            'requested_in_time' => now()->toDateTimeString(),
            'requested_out_time' => now()->toDateTimeString(),
            'workflow_stage' => 'Requested',
            'status' => 'pending',
        ]);

        $keptSector = AttendanceRequest::query()->create([
            'employee_id' => 4502,
            'sector_id' => 3,
            'device_type' => 'zkteco',
            'device_identifier' => 'SN-ENRICH-1',
            'request_date' => now()->toDateString(),
            'requested_in_time' => now()->toDateTimeString(),
            'requested_out_time' => now()->toDateTimeString(),
            'workflow_stage' => 'Requested',
            'status' => 'pending',
        ]);

        Http::fake([
            'http://erp.test/api/v1/integration/zkteco/resolve-pin/*' => Http::response([
                'data' => [
                    'employeeId' => 9901,
                    'emp_id' => 'emp-4501',
                    'name' => 'Enrich User',
                    'designation' => 'Officer',
                    'department' => 'Ops',
                    'sectorId' => 7,
                ],
            ], 200),
        ]);

        $this->artisan('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--days' => 14,
        ])->assertExitCode(0);

        $nullSector->refresh();
        $keptSector->refresh();

        $this->assertSame(7, (int) $nullSector->sector_id);
        $this->assertSame(3, (int) $keptSector->sector_id);
    }

    public function test_repair_enrich_warms_cache_so_grid_shows_designation(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
            'erp.timeout' => 15,
            'zkteco.attendance_repair.enrich_enabled' => true,
            'zkteco.attendance_repair.master_sync_enabled' => false,
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'Head Office']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response(['data' => []], 200),
            'http://erp.test/api/v1/getEmployeeListSearch*' => Http::response(['data' => []], 200),
            'http://erp.test/api/v1/getemployeelisturl' => Http::response(['data' => []], 200),
            'http://erp.test/api/v1/integration/zkteco/resolve-pin/45' => Http::response([
                'data' => [
                    'employeeId' => 45,
                    'emp_id' => 'emp-45',
                    'name' => 'Md. Shamsur Rahman',
                    'designation' => 'Assistant Manager',
                    'department' => 'HR & Admin',
                    'sectorId' => 1,
                ],
            ], 200),
        ]);

        $request = AttendanceRequest::query()->create([
            'employee_id' => 45,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'device_identifier' => 'VGU6251500098',
            'request_date' => now()->toDateString(),
            'requested_in_time' => now()->toDateTimeString(),
            'requested_out_time' => now()->toDateTimeString(),
            'workflow_stage' => 'Requested',
            'status' => 'pending',
        ]);

        $this->artisan('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--days' => 14,
            '--employee-id' => 45,
        ])->assertExitCode(0);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [['id' => 1, 'name' => 'Head Office']],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response(['data' => []], 200),
            'http://erp.test/api/v1/getEmployeeListSearch*' => Http::response(['data' => []], 200),
            'http://erp.test/api/v1/getemployeelisturl' => Http::response(['data' => []], 200),
            'http://erp.test/api/v1/integration/zkteco/resolve-pin/*' => Http::response(['data' => null], 404),
        ]);

        $rows = AttendanceRequest::query()->whereKey($request->id)->paginate(20);
        $meta = app(AttendanceRequestGridPresenter::class)->forRows($rows, 'session-token');

        $this->assertSame('Md. Shamsur Rahman', $meta[$request->id]['employee_name']);
        $this->assertSame('Assistant Manager', $meta[$request->id]['designation']);
        $this->assertSame('HR & Admin', $meta[$request->id]['department']);
        $this->assertSame('Head Office', $meta[$request->id]['sector_name']);
    }

    public function test_repair_enrich_backfills_incomplete_metadata_and_persists_erp_employees_mirror(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => 'service-token',
            'erp.timeout' => 15,
            'zkteco.attendance_repair.enrich_enabled' => true,
            'zkteco.attendance_repair.enrich_max_pins_per_run' => 150,
            'zkteco.attendance_repair.master_sync_enabled' => false,
        ]);

        AttendanceDevice::query()->create([
            'device_sn' => 'SN-META-2',
            'device_identifier' => 'SN-META-2',
            'device_name' => 'Gate',
            'device_type' => 'zkteco',
            'sector_id' => 1,
            'status' => 'approved',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 2,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'device_identifier' => 'SN-META-2',
            'request_date' => now()->toDateString(),
            'requested_in_time' => now()->toDateTimeString(),
            'requested_out_time' => now()->toDateTimeString(),
            'workflow_stage' => 'Requested',
            'status' => 'pending',
        ]);

        Http::fake([
            'http://erp.test/api/v1/integration/zkteco/resolve-pin/*' => Http::response([
                'data' => [
                    'employeeId' => 2,
                    'emp_id' => 'emp-101',
                    'name' => 'Sirajul Islam',
                    'designation' => null,
                    'department' => null,
                    'sectorId' => null,
                ],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    [
                        'emp_id' => 'emp-101',
                        'first_name' => 'Sirajul',
                        'last_name' => 'Islam',
                        'designation' => 'Officer',
                        'department' => 'Production',
                    ],
                ],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearch*' => Http::response(['data' => []], 200),
            'http://erp.test/api/v1/getemployeelisturl' => Http::response(['data' => []], 200),
        ]);

        $this->artisan('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--days' => 14,
            '--employee-id' => 2,
        ])->assertExitCode(0);

        $mirror = \App\Models\ErpEmployee::query()->where('pin', 2)->first();
        $this->assertNotNull($mirror);
        $this->assertSame('Sirajul Islam', $mirror->name);
        $this->assertSame('Officer', $mirror->designation_name);
        $this->assertSame('Production', $mirror->department_name);
    }

    public function test_repair_command_succeeds_when_enrich_throws(): void
    {
        config([
            'erp.enabled' => true,
            'zkteco.attendance_repair.enrich_enabled' => true,
            'zkteco.attendance_repair.master_sync_enabled' => false,
        ]);

        AttendanceDevice::query()->create([
            'device_sn' => 'SN-ENRICH-THROW',
            'device_identifier' => 'SN-ENRICH-THROW',
            'device_name' => 'Gate',
            'device_type' => 'zkteco',
            'sector_id' => 7,
            'status' => 'approved',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 4509,
            'sector_id' => null,
            'device_type' => 'zkteco',
            'device_identifier' => 'SN-ENRICH-THROW',
            'request_date' => now()->toDateString(),
            'requested_in_time' => now()->toDateTimeString(),
            'requested_out_time' => now()->toDateTimeString(),
            'workflow_stage' => 'Requested',
            'status' => 'pending',
        ]);

        $this->mock(ErpApiClient::class, function ($mock) {
            $mock->shouldReceive('isEnabled')->andReturn(true);
            $mock->shouldReceive('zktecoPinNeedsEnrichment')->andThrow(new \RuntimeException('ERP timeout'));
        });

        $this->artisan('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--days' => 14,
            '--skip-master-sync' => true,
        ])->assertExitCode(0);
    }
}
