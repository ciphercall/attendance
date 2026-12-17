<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\User;
use App\Models\ZktecoRawLog;
use App\Services\ZKTeco\ZktecoDashboardService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ZktecoDashboardDevicesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_dashboard_lists_unregistered_device_from_raw_logs(): void
    {
        $admin = $this->makePrivilegedUser();

        ZktecoRawLog::query()->create([
            'device_sn' => 'LIVE-SN-001',
            'endpoint' => '/iclock/cdata',
            'method' => 'POST',
            'ip' => '192.168.1.50',
            'created_at' => now(),
        ]);

        $stats = app(ZktecoDashboardService::class)->stats($admin);
        $device = collect($stats['devices'])->firstWhere('sn', 'LIVE-SN-001');

        $this->assertNotNull($device);
        $this->assertSame('unregistered', $device['registry_status']);
        $this->assertFalse($device['is_approved']);
    }

    public function test_dashboard_marks_pending_registry_device(): void
    {
        $admin = $this->makePrivilegedUser();

        ZktecoRawLog::query()->create([
            'device_sn' => 'PENDING-SN-001',
            'endpoint' => '/iclock/ping',
            'method' => 'GET',
            'created_at' => now(),
        ]);

        AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_sn' => 'PENDING-SN-001',
            'device_identifier' => 'PENDING-SN-001',
            'device_name' => 'Gate A',
            'status' => 'pending',
        ]);

        $stats = app(ZktecoDashboardService::class)->stats($admin);
        $device = collect($stats['devices'])->firstWhere('sn', 'PENDING-SN-001');

        $this->assertNotNull($device);
        $this->assertSame('pending', $device['registry_status']);
        $this->assertSame('Gate A', $device['name']);
        $this->assertGreaterThanOrEqual(1, $stats['pending_approval_devices']);
    }

    public function test_dashboard_marks_approved_registry_device(): void
    {
        $admin = $this->makePrivilegedUser();

        ZktecoRawLog::query()->create([
            'device_sn' => 'APPROVED-SN-001',
            'endpoint' => '/iclock/cdata',
            'method' => 'POST',
            'created_at' => now(),
        ]);

        AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_sn' => 'APPROVED-SN-001',
            'device_identifier' => 'APPROVED-SN-001',
            'device_name' => 'Main Gate',
            'sector_id' => 1,
            'status' => 'approved',
        ]);

        $stats = app(ZktecoDashboardService::class)->stats($admin);
        $device = collect($stats['devices'])->firstWhere('sn', 'APPROVED-SN-001');

        $this->assertNotNull($device);
        $this->assertSame('approved', $device['registry_status']);
        $this->assertTrue($device['is_approved']);
    }

    public function test_dashboard_keeps_approved_status_after_device_re_registration(): void
    {
        config(['erp.enabled' => false]);

        $admin = $this->makePrivilegedUser();
        $registry = app(\App\Services\AttendanceDeviceRegistryService::class);

        ZktecoRawLog::query()->create([
            'device_sn' => 'APPROVED-PERSIST-001',
            'endpoint' => '/iclock/cdata',
            'method' => 'POST',
            'created_at' => now(),
        ]);

        $device = $registry->registerZktecoDevice('APPROVED-PERSIST-001');
        $registry->approve($device, $admin, 1);

        $registry->registerZktecoDevice('APPROVED-PERSIST-001', [
            'device_name' => 'After Ping',
        ]);

        $stats = app(ZktecoDashboardService::class)->stats($admin);
        $deviceRow = collect($stats['devices'])->firstWhere('sn', 'APPROVED-PERSIST-001');

        $this->assertNotNull($deviceRow);
        $this->assertSame('approved', $deviceRow['registry_status']);
        $this->assertTrue($deviceRow['is_approved']);
    }

    public function test_dashboard_marks_device_online_when_recent_log_exists(): void
    {
        $admin = $this->makePrivilegedUser();

        ZktecoRawLog::query()->create([
            'device_sn' => 'ONLINE-SN-001',
            'endpoint' => '/iclock/ping',
            'method' => 'GET',
            'created_at' => Carbon::now()->subMinute(),
        ]);

        $stats = app(ZktecoDashboardService::class)->stats($admin);
        $device = collect($stats['devices'])->firstWhere('sn', 'ONLINE-SN-001');

        $this->assertNotNull($device);
        $this->assertTrue($device['is_online']);
    }

    private function makePrivilegedUser(): User
    {
        return User::factory()->create([
            'is_super_admin' => true,
        ]);
    }
}
