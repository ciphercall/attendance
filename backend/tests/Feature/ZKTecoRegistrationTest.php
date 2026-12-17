<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\User;
use App\Models\ZktecoDeviceUser;
use App\Services\ZKTeco\DeviceCommandQueue;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ZKTecoRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_register_user_queues_device_command(): void
    {
        $user = User::factory()->create([
            'email' => 'zk@example.com',
            'password' => Hash::make('password'),
            'is_super_admin' => true,
        ]);

        AttendanceDevice::query()->create([
            'device_sn' => 'SN-REG-1',
            'device_identifier' => 'SN-REG-1',
            'device_type' => 'zkteco',
            'sector_id' => 5,
            'status' => 'approved',
        ]);

        $token = auth('api')->login($user);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/zkteco/register-user', [
                'device_sn' => 'SN-REG-1',
                'sector_id' => 5,
                'employee_id' => 42,
                'name' => 'Test Employee',
            ]);

        $response->assertCreated();
        $this->assertDatabaseHas('zkteco_device_users', [
            'device_sn' => 'SN-REG-1',
            'pin' => 42,
        ]);
        $this->assertDatabaseHas('zkteco_device_commands', [
            'device_sn' => 'SN-REG-1',
        ]);
    }

    public function test_command_queue_registers_user_locally(): void
    {
        $queue = app(DeviceCommandQueue::class);

        $user = $queue->queueUserRegistration([
            'device_sn' => 'SN-LOCAL',
            'sector_id' => 1,
            'employeeId' => 99,
            'pin' => 99,
            'name' => 'Local User',
        ]);

        $this->assertInstanceOf(ZktecoDeviceUser::class, $user);
        $this->assertSame('SN-LOCAL', $user->device_sn);
    }
}
