<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;
use App\Models\HikvisionDeviceUser;
use App\Services\Hikvision\HikvisionPersonIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HikvisionUserSetupAckTest extends TestCase
{
    use RefreshDatabase;

    private function device(): HikvisionDevice
    {
        $attendance = AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_identifier' => 'GR9698632',
            'device_sn' => 'GR9698632',
            'device_name' => 'Hikvision MinMoe',
            'status' => 'approved',
            'sector_id' => 1,
        ]);

        return HikvisionDevice::query()->create([
            'device_id' => 'GR9698632',
            'attendance_device_id' => $attendance->id,
            'status' => 'registered',
        ]);
    }

    private function ackedSetup(HikvisionDevice $device, string $employeeNo, string $name): HikvisionDeviceCommand
    {
        return HikvisionDeviceCommand::query()->create([
            'device_id' => $device->device_id,
            'employee_no' => $employeeNo,
            'command_type' => 'user_setup',
            'uuid' => 'uuid-'.$employeeNo,
            'url' => 'PUT /ISAPI/AccessControl/UserInfo/SetUp?format=json',
            'data_format' => 'jsonData',
            'command_data' => json_encode([
                'UserInfo' => ['employeeNo' => $employeeNo, 'name' => $name],
            ]),
            'status' => 'acked',
            'result_status' => 200,
            'result_data' => null,
        ]);
    }

    public function test_an_acked_user_setup_creates_the_local_user_row(): void
    {
        $device = $this->device();
        $command = $this->ackedSetup($device, '120', 'Employee One Twenty');

        app(HikvisionPersonIngestionService::class)->handleCommandResult($device, $command);

        $user = HikvisionDeviceUser::query()
            ->where('device_id', 'GR9698632')
            ->where('employee_no', '120')
            ->first();

        $this->assertNotNull($user);
        $this->assertSame('Employee One Twenty', $user->name);
        $this->assertSame(120, (int) $user->employee_id);
        $this->assertSame('active', $user->status);
        $this->assertNotNull($user->synced_at);
    }

    public function test_an_acked_user_setup_with_no_result_body_still_records_the_user(): void
    {
        $device = $this->device();
        $command = $this->ackedSetup($device, '1904', 'Employee 1904');

        // result_data is null: the device ack carries no body. The row must still appear.
        $this->assertNull($command->result_data);

        app(HikvisionPersonIngestionService::class)->handleCommandResult($device, $command);

        $this->assertDatabaseHas('hikvision_device_users', [
            'device_id' => 'GR9698632',
            'employee_no' => '1904',
        ]);
    }

    public function test_a_repeated_ack_does_not_duplicate_the_user_row(): void
    {
        $device = $this->device();
        $command = $this->ackedSetup($device, '120', 'Employee One Twenty');
        $service = app(HikvisionPersonIngestionService::class);

        $service->handleCommandResult($device, $command);
        $service->handleCommandResult($device, $command);

        $this->assertSame(1, HikvisionDeviceUser::query()
            ->where('device_id', 'GR9698632')
            ->where('employee_no', '120')
            ->count());
    }

    public function test_the_ack_refreshes_the_attendance_device_user_count(): void
    {
        $device = $this->device();
        $command = $this->ackedSetup($device, '120', 'Employee One Twenty');

        app(HikvisionPersonIngestionService::class)->handleCommandResult($device, $command);

        $this->assertSame(1, (int) $device->attendanceDevice->fresh()->registered_users_count);
    }

    public function test_a_user_setup_without_an_employee_no_is_ignored(): void
    {
        $device = $this->device();
        $command = $this->ackedSetup($device, '', 'Nameless');

        app(HikvisionPersonIngestionService::class)->handleCommandResult($device, $command);

        $this->assertSame(0, HikvisionDeviceUser::query()->count());
    }
}
