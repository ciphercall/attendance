<?php

namespace Tests\Feature;

use App\Livewire\MachinesAttendance\AttendanceDevicesPage;
use App\Models\AttendanceDevice;
use App\Models\User;
use App\Services\AccessControlService;
use App\Services\AttendanceDeviceRegistryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class AttendanceDevicesSectorIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_attendance_devices_page_shows_missing_session_warning_when_erp_enabled_without_bridged_token(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $response = $this->actingAs($user, 'web')->get('/machines-attendance/attendance-devices');

        $response->assertOk();
        $response->assertSee('ERP session not available');
    }

    public function test_attendance_devices_page_uses_user_session_token_for_sector_fetch(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [
                    ['id' => 10, 'name' => 'Farm A'],
                    ['id' => 20, 'name' => 'Farm B'],
                ],
            ], 200),
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $response = $this->actingAs($user, 'web')
            ->withSession(['erp.auth.token' => 'session-erp-token'])
            ->get('/machines-attendance/attendance-devices');

        $response->assertOk();
        $response->assertDontSee('ERP session not available');

        Http::assertSentCount(1);
    }

    public function test_device_approval_succeeds_for_sector_loaded_from_session_token(): void
    {
        config([
            'erp.enabled' => true,
            'erp.base_url' => 'http://erp.test',
        ]);

        Http::fake([
            'http://erp.test/api/v1/allsectors' => Http::response([
                'data' => [
                    ['id' => 10, 'name' => 'Head Office'],
                ],
            ], 200),
        ]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $device = AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_identifier' => 'SN-APPROVE-1',
            'device_sn' => 'SN-APPROVE-1',
            'device_name' => 'Approval Device',
            'status' => 'pending',
        ]);

        app(AccessControlService::class)->assertSectorAccess(10, $user, 'session-erp-token');
        $updated = app(AttendanceDeviceRegistryService::class)->approve($device, $user, 10, 'session-erp-token');

        $this->assertSame(10, (int) $updated->sector_id);
        $this->assertSame('approved', (string) $updated->status);
    }

    public function test_register_does_not_reset_approved_status_after_iclock_ping(): void
    {
        config(['erp.enabled' => false]);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);

        $registry = app(AttendanceDeviceRegistryService::class);

        $device = $registry->registerZktecoDevice('SN-PERSIST-1', [
            'device_name' => 'Gate Device',
        ]);

        $this->assertSame('pending', $device->status);

        $approved = $registry->approve($device, $user, 1);
        $this->assertSame('approved', $approved->status);
        $this->assertSame(1, (int) $approved->sector_id);

        $afterPing = $registry->registerZktecoDevice('SN-PERSIST-1', [
            'device_name' => 'Gate Device Updated',
        ]);

        $this->assertSame('approved', $afterPing->status);
        $this->assertSame(1, (int) $afterPing->sector_id);
        $this->assertSame('Gate Device Updated', $afterPing->device_name);
    }

    public function test_register_does_not_reset_rejected_status(): void
    {
        $device = AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_identifier' => 'SN-REJECTED-1',
            'device_sn' => 'SN-REJECTED-1',
            'status' => 'rejected',
        ]);

        $afterPing = app(AttendanceDeviceRegistryService::class)->registerZktecoDevice('SN-REJECTED-1');

        $this->assertSame('rejected', $afterPing->status);
    }
}

