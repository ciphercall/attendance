<?php

namespace Tests\Feature;

use App\Livewire\Zkteco\RegisterUserPage;
use App\Models\AttendanceDevice;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;
use App\Models\HikvisionDeviceUser;
use App\Models\User;
use App\Models\ZktecoDeviceUser;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RegisterUserPageVendorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    private function operator(): User
    {
        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $user->assignRole('Super Admin');

        return $user;
    }

    private function hikvisionDevice(string $serial = 'GR9698632', int $sectorId = 1): HikvisionDevice
    {
        $attendance = AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_identifier' => $serial,
            'device_sn' => $serial,
            'device_name' => 'Hikvision MinMoe',
            'status' => 'approved',
            'sector_id' => $sectorId,
        ]);

        return HikvisionDevice::query()->create([
            'device_id' => $serial,
            'attendance_device_id' => $attendance->id,
            'status' => 'registered',
        ]);
    }

    private function zktecoDevice(string $serial = 'VGU6251500098', int $sectorId = 1): AttendanceDevice
    {
        return AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_identifier' => $serial,
            'device_sn' => $serial,
            'device_name' => 'ZKTeco SenseFace',
            'status' => 'approved',
            'sector_id' => $sectorId,
        ]);
    }

    public function test_a_hikvision_device_lists_its_own_users(): void
    {
        $user = $this->operator();
        $device = $this->hikvisionDevice();

        HikvisionDeviceUser::query()->create([
            'device_id' => $device->device_id,
            'employee_no' => '120',
            'employee_id' => 120,
            'name' => 'Employee One Twenty',
            'status' => 'active',
            'synced_at' => now(),
        ]);

        $component = Livewire::actingAs($user)->test(RegisterUserPage::class);
        $component->call('selectDevice', 'GR9698632', 'Hikvision GR9698632');

        $rows = $component->viewData('rows');

        $this->assertCount(1, $rows);
        $this->assertSame('hikvision', $rows[0]['vendor']);
        $this->assertSame('120', (string) $rows[0]['pin']);
        $this->assertSame('Employee One Twenty', $rows[0]['name']);
        $this->assertSame(1, $component->viewData('rowTotal'));
    }

    public function test_a_zkteco_device_still_lists_its_own_users(): void
    {
        $user = $this->operator();
        $this->zktecoDevice();

        ZktecoDeviceUser::query()->create([
            'device_sn' => 'VGU6251500098',
            'employee_id' => 11,
            'pin' => 11,
            'name' => 'Md Maruf Hasan',
            'status' => 'active',
        ]);

        $component = Livewire::actingAs($user)->test(RegisterUserPage::class);
        $component->call('selectDevice', 'VGU6251500098', 'VGU6251500098');

        $rows = $component->viewData('rows');

        $this->assertCount(1, $rows);
        $this->assertSame('zkteco', $rows[0]['vendor']);
        $this->assertSame(11, (int) $rows[0]['pin']);
    }

    public function test_the_registered_stat_reflects_the_selected_device_not_the_global_count(): void
    {
        $user = $this->operator();
        $device = $this->hikvisionDevice();
        $this->zktecoDevice();

        // A ZKTeco user on another device must not inflate the Hikvision count.
        ZktecoDeviceUser::query()->create([
            'device_sn' => 'VGU6251500098',
            'employee_id' => 11,
            'pin' => 11,
            'name' => 'ZKTeco User',
            'status' => 'active',
        ]);

        HikvisionDeviceUser::query()->create([
            'device_id' => $device->device_id,
            'employee_no' => '120',
            'employee_id' => 120,
            'name' => 'Hikvision User',
            'status' => 'active',
        ]);

        $component = Livewire::actingAs($user)->test(RegisterUserPage::class);
        $component->call('selectDevice', 'GR9698632', 'Hikvision GR9698632');

        $this->assertSame(1, $component->viewData('stats')['registered']);
    }

    public function test_a_queued_hikvision_command_appears_in_the_per_pin_queue(): void
    {
        $user = $this->operator();
        $device = $this->hikvisionDevice();

        HikvisionDeviceCommand::query()->create([
            'device_id' => $device->device_id,
            'employee_no' => '120',
            'command_type' => 'user_setup',
            'uuid' => 'uuid-1',
            'url' => 'PUT /ISAPI/AccessControl/UserInfo/SetUp?format=json',
            'data_format' => 'jsonData',
            'status' => 'pending',
        ]);

        $component = Livewire::actingAs($user)->test(RegisterUserPage::class);
        $component->set('pendingPin', 120);
        $component->set('pendingDeviceSn', 'GR9698632');

        $summary = $component->instance()->commandSummary;

        $this->assertSame(1, $summary['pending']);
        $this->assertSame(0, $summary['acked']);
    }

    public function test_is_update_on_device_is_true_for_an_existing_hikvision_user(): void
    {
        $user = $this->operator();
        $device = $this->hikvisionDevice();

        HikvisionDeviceUser::query()->create([
            'device_id' => $device->device_id,
            'employee_no' => '120',
            'employee_id' => 120,
            'name' => 'Employee One Twenty',
            'status' => 'active',
        ]);

        $component = Livewire::actingAs($user)->test(RegisterUserPage::class);
        $component->call('selectDevice', 'GR9698632', 'Hikvision GR9698632');
        $component->set('employee_id', 120);

        $this->assertTrue($component->instance()->isUpdateOnDevice);
    }

    public function test_the_pin_collision_guard_rejects_a_pin_already_on_the_hikvision_device(): void
    {
        $user = $this->operator();
        $device = $this->hikvisionDevice();

        HikvisionDeviceUser::query()->create([
            'device_id' => $device->device_id,
            'employee_no' => '120',
            'employee_id' => 120,
            'name' => 'Employee One Twenty',
            'status' => 'active',
        ]);

        $component = Livewire::actingAs($user)->test(RegisterUserPage::class);
        $component->call('selectSector', 1, 'Head Office (1)');
        $component->call('selectDevice', 'GR9698632', 'Hikvision GR9698632');
        // Order matters: setting employee_search fires updatedEmployeeSearch(), which
        // clears the new-user flag, so the flag must be set afterwards.
        $component->set('employee_search', 'New Person');
        $component->call('selectNewUser');
        $component->set('manual_pin', 120);
        $component->call('register');

        $component->assertHasErrors('manual_pin');
    }

    public function test_with_no_device_selected_both_vendors_are_listed(): void
    {
        $user = $this->operator();
        $device = $this->hikvisionDevice();
        $this->zktecoDevice();

        ZktecoDeviceUser::query()->create([
            'device_sn' => 'VGU6251500098',
            'employee_id' => 11,
            'pin' => 11,
            'name' => 'ZKTeco User',
            'status' => 'active',
        ]);

        HikvisionDeviceUser::query()->create([
            'device_id' => $device->device_id,
            'employee_no' => '120',
            'employee_id' => 120,
            'name' => 'Hikvision User',
            'status' => 'active',
        ]);

        $component = Livewire::actingAs($user)->test(RegisterUserPage::class);

        $vendors = array_column($component->viewData('rows'), 'vendor');

        $this->assertContains('zkteco', $vendors);
        $this->assertContains('hikvision', $vendors);
    }
}
