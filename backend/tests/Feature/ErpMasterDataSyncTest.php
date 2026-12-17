<?php

namespace Tests\Feature;

use App\Models\AttendanceRequest;
use App\Models\ErpEmployee;
use App\Models\ErpSector;
use App\Services\Attendance\AttendanceRequestGridPresenter;
use App\Services\Erp\ErpMasterDataSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ErpMasterDataSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_sync_persists_sectors_employees_and_grid_reads_local_mirror(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => '',
            'erp.timeout' => 15,
            'zkteco.attendance_repair.master_sync_enabled' => true,
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [
                    ['id' => 1, 'name' => 'Head Office', 'isFarm' => 0],
                ],
            ], 200),
            'http://erp.test/api/v1/empfacility*' => Http::response([
                'data' => [
                    [
                        'employeeId' => 45,
                        'employeeIdString' => 'emp-45',
                        'employeeName' => 'Md. Shamsur Rahman (emp-45)',
                        'sector' => ['id' => 1, 'name' => 'Head Office'],
                        'department' => ['id' => 9, 'name' => 'ICT'],
                        'designation' => ['id' => 4, 'name' => 'Manager'],
                        'status' => 'approved',
                    ],
                ],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 1000, 'total' => 1],
            ], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response([
                'data' => [
                    [
                        'emp_id' => 'emp-45',
                        'first_name' => 'Md. Shamsur',
                        'last_name' => 'Rahman',
                        'department' => 'ICT',
                        'designation' => 'Manager',
                    ],
                ],
            ], 200),
        ]);

        $this->artisan('zkteco:sync-erp-master-data', ['--force' => true])->assertExitCode(0);

        $this->assertDatabaseHas('erp_sectors', ['id' => 1, 'name' => 'Head Office']);
        $this->assertDatabaseHas('erp_employees', [
            'erp_employee_id' => 45,
            'pin' => 45,
            'department_name' => 'ICT',
            'designation_name' => 'Manager',
            'sector_id' => 1,
        ]);
        $this->assertDatabaseHas('erp_departments', ['name' => 'ICT']);
        $this->assertDatabaseHas('erp_designations', ['name' => 'Manager']);

        $request = AttendanceRequest::query()->create([
            'employee_id' => 45,
            'sector_id' => null,
            'device_type' => 'zkteco',
            'device_identifier' => 'SN-TEST',
            'request_date' => now()->toDateString(),
            'requested_in_time' => now()->toDateTimeString(),
            'requested_out_time' => now()->toDateTimeString(),
            'workflow_stage' => 'Requested',
            'status' => 'pending',
        ]);

        $paginator = new LengthAwarePaginator([$request], 1, 15);
        $meta = app(AttendanceRequestGridPresenter::class)->forRows($paginator, null);

        $this->assertSame('Md. Shamsur Rahman', $meta[$request->id]['employee_name']);
        $this->assertSame('Head Office', $meta[$request->id]['sector_name']);
        $this->assertSame('Manager', $meta[$request->id]['designation']);
        $this->assertSame('ICT', $meta[$request->id]['department']);
    }

    public function test_a_failed_facility_fetch_is_reported_instead_of_a_silent_zero(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => '',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response(['data' => []], 200),
            'http://erp.test/api/v1/empfacility*' => Http::response(['message' => 'Unauthenticated'], 500),
        ]);

        $stats = app(ErpMasterDataSyncService::class)->sync(null, false);

        $this->assertSame(0, $stats['directory']);
        $this->assertNotNull($stats['error'], 'A failed fetch must be reported, not swallowed.');
        $this->assertStringContainsString('HTTP 500', (string) $stats['error']);
    }

    public function test_repair_runs_master_sync_when_enabled(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.token' => '',
            'zkteco.attendance_repair.master_sync_enabled' => true,
            'zkteco.attendance_repair.enrich_enabled' => false,
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response(['data' => [['id' => 2, 'name' => 'Farm A']]], 200),
            'http://erp.test/api/v1/empfacility*' => Http::response(['data' => []], 200),
            'http://erp.test/api/v1/getEmployeeListSearchinfo*' => Http::response(['data' => []], 200),
        ]);

        $this->artisan('zkteco:repair-attendance-requests', [
            '--force' => true,
            '--days' => 14,
            '--skip-enrich' => true,
        ])->assertExitCode(0);

        $this->assertTrue(ErpSector::query()->whereKey(2)->exists());
        $this->assertSame(0, ErpEmployee::query()->count());
    }
}
