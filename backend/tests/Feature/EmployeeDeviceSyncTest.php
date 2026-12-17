<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\DeviceUserChangeTask;
use App\Models\ErpEmployee;
use App\Models\ZktecoDeviceCommand;
use App\Models\ZktecoDeviceUser;
use App\Services\ZKTeco\ZktecoDevicePresence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class EmployeeDeviceSyncTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'device-sync-token';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'integration.service_token' => self::TOKEN,
            'devices.sync.enabled' => true,
            'devices.change_retry.enabled' => true,
            'hikvision.sync.query_after_push' => false,
        ]);

        $this->mockPresence(true);
    }

    private function mockPresence(bool $online): void
    {
        $this->mock(ZktecoDevicePresence::class, function ($mock) use ($online): void {
            $mock->shouldReceive('isOnline')->andReturn($online);
            $mock->shouldReceive('lastSeen')->andReturn($online ? now() : null);
            $mock->shouldReceive('lastSeenBySn')->andReturn([]);
        });
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function payload(string $event = 'terminated', array $overrides = []): array
    {
        return array_replace_recursive([
            'event' => $event,
            'request_id' => 'req-0001',
            'occurred_at' => now()->toDateTimeString(),
            'employee' => [
                'id' => 101,
                'emp_id' => 'emp-101',
                'pin' => 101,
                'name' => 'Rahim Uddin',
            ],
            'sector_id' => 1,
        ], $overrides);
    }

    private function send(array $payload, ?string $token = self::TOKEN): TestResponse
    {
        $headers = ['Accept' => 'application/json'];

        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        return $this->postJson('/api/v1/integration/employee-device-sync', $payload, $headers);
    }

    public function test_a_missing_or_wrong_token_is_rejected(): void
    {
        $this->zktecoDevice();

        $this->send($this->payload(), null)->assertStatus(401);
        $this->send($this->payload(), 'wrong-token')->assertStatus(401);
    }

    public function test_a_termination_removes_the_employee_from_the_device(): void
    {
        $this->zktecoDevice();
        $this->employee(101, 'Rahim Uddin');

        ZktecoDeviceUser::query()->create([
            'device_sn' => 'SYNC-SN-001',
            'employee_id' => 101,
            'pin' => 101,
            'name' => 'Rahim Uddin',
            'status' => 'active',
        ]);

        $this->send($this->payload('terminated'))
            ->assertOk()
            ->assertJsonPath('action', 'delete')
            ->assertJsonPath('summary.updated', 1)
            ->assertJsonPath('devices.0.status', 'updated');

        $this->assertGreaterThan(0, ZktecoDeviceCommand::query()->where('device_sn', 'SYNC-SN-001')->where('pin', 101)->count());

        // The local roster row must be gone, or the ADMS snapshot reconcile
        // would resurrect the user on the next device poll.
        $this->assertNotNull(
            ZktecoDeviceUser::withTrashed()->where('device_sn', 'SYNC-SN-001')->where('pin', 101)->first()?->deleted_at
        );

        $this->assertDatabaseHas('erp_employees', [
            'erp_employee_id' => 101,
            'employment_status' => ErpEmployee::STATUS_TERMINATED,
        ]);

        $this->assertDatabaseHas('device_user_change_tasks', [
            'erp_employee_id' => 101,
            'action' => 'delete',
            'status' => DeviceUserChangeTask::STATUS_QUEUED,
        ]);
    }

    public function test_an_approval_adds_an_unknown_employee_and_queues_the_user(): void
    {
        $this->zktecoDevice();

        $this->send($this->payload('approved', ['request_id' => 'req-approve-1']))
            ->assertOk()
            ->assertJsonPath('action', 'add')
            ->assertJsonPath('summary.updated', 1);

        $this->assertDatabaseHas('erp_employees', [
            'erp_employee_id' => 101,
            'employment_status' => ErpEmployee::STATUS_APPROVED,
        ]);

        $this->assertGreaterThan(0, ZktecoDeviceCommand::query()->where('device_sn', 'SYNC-SN-001')->where('pin', 101)->count());
    }

    public function test_the_same_request_id_is_idempotent(): void
    {
        $this->zktecoDevice();

        $first = $this->send($this->payload('approved', ['request_id' => 'req-dupe']));
        $first->assertOk();

        $commandsAfterFirst = ZktecoDeviceCommand::query()->count();

        $second = $this->send($this->payload('approved', ['request_id' => 'req-dupe']));
        $second->assertOk();
        $this->assertSame($commandsAfterFirst, ZktecoDeviceCommand::query()->count());
        $this->assertSame(1, \App\Models\DeviceUserChangeBatch::query()->count());
    }

    public function test_an_offline_device_keeps_a_pending_task_with_its_reason(): void
    {
        $this->mockPresence(false);
        $this->zktecoDevice();

        $this->send($this->payload('terminated', ['request_id' => 'req-offline']))
            ->assertOk()
            ->assertJsonPath('summary.pending', 1)
            ->assertJsonPath('devices.0.status', 'pending')
            ->assertJsonPath('devices.0.reason', 'offline');

        $this->assertDatabaseHas('device_user_change_tasks', [
            'erp_employee_id' => 101,
            'action' => 'delete',
            'status' => DeviceUserChangeTask::STATUS_PENDING,
            'last_error' => 'offline',
        ]);

        $this->assertSame(0, ZktecoDeviceCommand::query()->count());
    }

    private function employee(int $id, string $name): ErpEmployee
    {
        return ErpEmployee::query()->create([
            'erp_employee_id' => $id,
            'emp_id' => (string) $id,
            'pin' => $id,
            'name' => $name,
            'sector_id' => 1,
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
