<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\ErpEmployee;
use App\Models\ZktecoDeviceCommand;
use App\Services\Erp\ErpMasterDataSyncService;
use App\Services\ZKTeco\ZktecoDevicePresence;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class DevicesNightlySyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);

        config([
            'devices.sync.enabled' => true,
            'zkteco.dashboard.auto_queue_user_queries' => false,
            'hikvision.sync.query_after_push' => false,
        ]);

        $this->mock(ZktecoDevicePresence::class, function ($mock): void {
            $mock->shouldReceive('isOnline')->andReturnTrue();
            $mock->shouldReceive('lastSeen')->andReturn(now());
            $mock->shouldReceive('lastSeenBySn')->andReturn([]);
        });
    }

    public function test_nightly_sync_is_scheduled_at_midnight_in_background(): void
    {
        $event = collect(app(Schedule::class)->events())->first(function ($scheduled) {
            $command = (string) ($scheduled->command ?? '');

            return str_contains($command, 'devices:nightly-sync');
        });

        $this->assertNotNull($event);
        $this->assertSame('0 0 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->runInBackground);
    }

    public function test_nightly_sync_refreshes_directory_then_queues_only_active_employees_on_approved_devices(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.master_sync.enabled' => true,
        ]);

        $this->mock(ErpMasterDataSyncService::class, function ($mock): void {
            $mock->shouldReceive('sync')
                ->once()
                ->with(config('erp.token'), false)
                ->andReturn([
                    'directory' => 2,
                    'sectors' => 1,
                    'departments' => 1,
                    'designations' => 1,
                    'employees' => 2,
                    'warmed' => 0,
                    'terminated' => 0,
                    'error' => null,
                ]);
        });

        $this->employee(101, 'Active One');
        $this->employee(102, 'Gone Two', ErpEmployee::STATUS_TERMINATED);
        $this->zktecoDevice();

        $this->artisan('devices:nightly-sync')->assertSuccessful();

        $this->assertGreaterThan(0, ZktecoDeviceCommand::query()->where('pin', 101)->count());
        $this->assertSame(0, ZktecoDeviceCommand::query()->where('pin', 102)->count());
    }

    public function test_nightly_sync_still_pushes_when_directory_refresh_fails(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.master_sync.enabled' => true,
        ]);

        $this->mock(ErpMasterDataSyncService::class, function ($mock): void {
            $mock->shouldReceive('sync')
                ->once()
                ->with(config('erp.token'), false)
                ->andThrow(new RuntimeException('ERP down'));
        });

        $this->employee(101, 'Active One');
        $this->zktecoDevice();

        $this->artisan('devices:nightly-sync')->assertSuccessful();

        $this->assertGreaterThan(0, ZktecoDeviceCommand::query()->where('pin', 101)->count());
    }

    public function test_nightly_sync_skips_directory_refresh_when_erp_disabled(): void
    {
        config([
            'erp.enabled' => false,
            'erp.base_url' => '',
        ]);

        $this->mock(ErpMasterDataSyncService::class, function ($mock): void {
            $mock->shouldNotReceive('sync');
        });

        $this->employee(101, 'Active One');
        $this->zktecoDevice();

        $this->artisan('devices:nightly-sync')->assertSuccessful();

        $this->assertGreaterThan(0, ZktecoDeviceCommand::query()->where('pin', 101)->count());
    }

    private function employee(int $id, string $name, string $status = ErpEmployee::STATUS_APPROVED, int $sectorId = 1): ErpEmployee
    {
        return ErpEmployee::query()->create([
            'erp_employee_id' => $id,
            'emp_id' => (string) $id,
            'pin' => $id,
            'name' => $name,
            'sector_id' => $sectorId,
            'employment_status' => $status,
        ]);
    }

    private function zktecoDevice(): AttendanceDevice
    {
        return AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_sn' => 'SYNC-SN-001',
            'device_identifier' => 'SYNC-SN-001',
            'device_name' => 'Sync Test Device',
            'sector_id' => 1,
            'status' => 'approved',
            'model' => 'F18',
        ]);
    }
}
