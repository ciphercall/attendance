<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\ErpEmployee;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;
use App\Models\HikvisionDeviceUser;
use App\Services\Devices\DeviceUserSyncService;
use App\Services\Hikvision\HikvisionCommandQueue;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class HikvisionBulkSyncTest extends TestCase
{
    use RefreshDatabase;

    private HikvisionDevice $device;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        config([
            'devices.sync.enabled' => true,
            'hikvision.sync.query_after_push' => false,
            'hikvision.commands.ttl_minutes' => 30,
            'hikvision.commands.max_attempts' => 3,
        ]);

        $attendance = AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_sn' => 'GR9698632',
            'device_identifier' => 'GR9698632',
            'device_name' => 'Gate',
            'sector_id' => 1,
            'status' => 'approved',
        ]);

        $this->device = HikvisionDevice::query()->create([
            'attendance_device_id' => $attendance->id,
            'device_id' => 'GR9698632',
            'serial_no' => 'GR9698632',
        ]);
    }

    public function test_a_bulk_sync_of_more_users_than_one_batch_is_not_starved_by_redelivery(): void
    {
        $ids = $this->employees(50);

        app(DeviceUserSyncService::class)->syncEmployees($ids, [$this->device->attendance_device_id]);
        $queue = app(HikvisionCommandQueue::class);

        $delivered = [];
        // Three polls of 20 slots = 60 slots for 50 commands. If a poll hands the
        // same rows back instead of moving on, only the first 20 ever arrive.
        for ($poll = 0; $poll < 3; $poll++) {
            foreach ($queue->pendingFor($this->device->device_id, 20) as $command) {
                $delivered[$command['UUID']] = true;
            }
            Carbon::setTestNow(Carbon::now()->addSeconds(31));
        }
        Carbon::setTestNow();

        $this->assertSame(50, HikvisionDeviceCommand::query()->where('command_type', 'user_setup')->count());
        $this->assertCount(
            50,
            $delivered,
            'Three polls must cover all 50 commands; redelivery must not monopolise the batch.'
        );
    }

    public function test_the_same_command_is_not_redelivered_on_the_immediate_next_poll(): void
    {
        $ids = $this->employees(3);
        app(DeviceUserSyncService::class)->syncEmployees($ids, [$this->device->attendance_device_id]);

        $queue = app(HikvisionCommandQueue::class);

        $first = $queue->pendingFor($this->device->device_id, 20);
        $second = $queue->pendingFor($this->device->device_id, 20);

        $this->assertCount(3, $first);
        $this->assertCount(0, $second, 'A command just handed out must not be offered again straight away.');
    }

    public function test_reconcile_promotes_rows_whose_setup_was_applied_but_never_acked(): void
    {
        // Exactly the production symptom: 200 users on the terminal, rows stuck
        // pending because the CommandResult ack never arrived.
        foreach (range(1, 5) as $i) {
            HikvisionDeviceUser::query()->create([
                'device_id' => $this->device->device_id,
                'employee_no' => (string) (2300 + $i),
                'employee_id' => 2300 + $i,
                'name' => 'Stuck '.$i,
                'status' => 'pending',
            ]);
            HikvisionDeviceCommand::query()->create([
                'device_id' => $this->device->device_id,
                'employee_no' => (string) (2300 + $i),
                'command_type' => 'user_setup',
                'uuid' => 'uuid-'.$i,
                'url' => '/ISAPI/AccessControl/UserInfo/SetUp',
                'data_format' => 'json',
                'status' => 'sent',
                'sent_at' => now()->subMinutes(2),
            ]);
        }

        $this->artisan('hikvision:reconcile-users')->assertExitCode(0);

        $this->assertSame(
            0,
            HikvisionDeviceUser::query()->where('status', 'pending')->count(),
            'Rows with a delivered user_setup must be promoted to active.'
        );
        $this->assertSame(5, HikvisionDeviceUser::query()->where('status', 'active')->count());
    }

    public function test_reconcile_leaves_rows_alone_when_nothing_was_ever_sent(): void
    {
        HikvisionDeviceUser::query()->create([
            'device_id' => $this->device->device_id,
            'employee_no' => '2999',
            'name' => 'Never Sent',
            'status' => 'pending',
        ]);

        $this->artisan('hikvision:reconcile-users')->assertExitCode(0);

        $this->assertSame(
            1,
            HikvisionDeviceUser::query()->where('status', 'pending')->count(),
            'Without any sent user_setup there is no evidence the device has the user.'
        );
    }

    /**
     * @return list<int>
     */
    private function employees(int $count): array
    {
        $ids = [];
        for ($i = 1; $i <= $count; $i++) {
            $id = 2300 + $i;
            ErpEmployee::query()->create([
                'erp_employee_id' => $id,
                'emp_id' => (string) $id,
                'pin' => (string) $id,
                'name' => 'Employee '.$i,
                'sector_id' => 1,
            ]);
            $ids[] = $id;
        }

        return $ids;
    }
}
