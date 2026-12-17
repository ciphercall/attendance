<?php

namespace Tests\Feature;

use App\Jobs\SyncDeviceUsersJob;
use App\Jobs\SyncErpMasterDataJob;
use App\Livewire\Devices\DeviceUserSyncPage;
use App\Models\AttendanceDevice;
use App\Models\DeviceUserChangeTask;
use App\Models\DeviceUserTemplate;
use App\Models\ErpEmployee;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;
use App\Models\HikvisionDeviceUser;
use App\Models\User;
use App\Models\ZktecoDeviceCommand;
use App\Models\ZktecoDeviceUser;
use App\Services\Devices\Adapters\HikvisionUserSyncAdapter;
use App\Services\Devices\DeviceUserSyncService;
use App\Services\Devices\DeviceUserSyncStatusService;
use App\Services\Hikvision\HikvisionCommandQueue;
use App\Services\Hikvision\HikvisionPersonIngestionService;
use App\Services\ZKTeco\ZktecoDevicePresence;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class DeviceUserSyncActiveScopeTest extends TestCase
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

    public function test_terminated_employees_are_hidden_and_never_synced(): void
    {
        $this->appUser();
        $this->employee(101, 'Active One');
        $this->employee(102, 'Gone Two', ErpEmployee::STATUS_TERMINATED);
        $this->zktecoDevice();

        Livewire::test(DeviceUserSyncPage::class)
            ->assertOk()
            ->assertSee('Active One')
            ->assertDontSee('Gone Two');

        $result = app(DeviceUserSyncService::class)->syncAll();

        $this->assertSame(1, $result['employees']);
        $this->assertGreaterThan(0, ZktecoDeviceCommand::query()->where('pin', 101)->count());
        $this->assertSame(0, ZktecoDeviceCommand::query()->where('pin', 102)->count());
    }

    public function test_sync_selected_devices_queues_a_device_first_run(): void
    {
        Queue::fake();

        $this->appUser();
        $this->employee(101, 'Active One');
        $this->employee(102, 'Gone Two', ErpEmployee::STATUS_TERMINATED);
        $device = $this->zktecoDevice();

        Livewire::test(DeviceUserSyncPage::class)
            ->set('selectedDevices', [$device->id])
            ->call('syncSelectedDevices')
            ->assertDispatched('toast');

        Queue::assertPushed(SyncDeviceUsersJob::class, function (SyncDeviceUsersJob $job) use ($device): bool {
            return ($job->options['mode'] ?? null) === 'devices_selected'
                && $job->deviceIds === [$device->id]
                && $job->employeeIds === [101];
        });
    }

    public function test_sync_all_devices_queues_every_active_employee(): void
    {
        Queue::fake();

        $this->appUser();
        $this->employee(101, 'Active One');
        $this->employee(102, 'Gone Two', ErpEmployee::STATUS_TERMINATED);
        $device = $this->zktecoDevice();

        Livewire::test(DeviceUserSyncPage::class)
            ->call('syncAllDevices')
            ->assertDispatched('toast');

        Queue::assertPushed(SyncDeviceUsersJob::class, function (SyncDeviceUsersJob $job) use ($device): bool {
            return ($job->options['mode'] ?? null) === 'devices_all'
                && $job->deviceIds === [$device->id]
                && $job->employeeIds === [101];
        });
    }

    public function test_the_page_queues_an_erp_directory_sync(): void
    {
        Queue::fake();

        $this->appUser();

        Livewire::test(DeviceUserSyncPage::class)
            ->call('armErpSync')
            ->assertSet('confirmErpSync', true)
            ->call('runErpSync')
            ->assertSet('confirmErpSync', false)
            ->assertDispatched('toast');

        Queue::assertPushed(SyncErpMasterDataJob::class);
        $this->assertSame('queued', app(\App\Services\Erp\ErpMasterSyncStatus::class)->snapshot()['status']);
    }

    public function test_a_single_push_refuses_a_terminated_employee(): void
    {
        $device = $this->zktecoDevice();
        $this->employee(101, 'Active One');
        $this->employee(102, 'Gone Two', ErpEmployee::STATUS_TERMINATED);

        $service = app(DeviceUserSyncService::class);

        $this->assertFalse($service->syncEmployeeToDevice(102, $device));

        // An id this app does not know is still pushable: biometric propagation
        // works for a user the terminal already holds.
        $this->assertTrue($service->syncEmployeeToDevice(999, $device));
    }

    public function test_purge_inactive_deletes_only_the_stale_user(): void
    {
        $this->appUser();
        $this->employee(101, 'Active One');
        $this->employee(102, 'Gone Two', ErpEmployee::STATUS_TERMINATED);
        $this->zktecoDevice();

        foreach ([101, 102] as $pin) {
            ZktecoDeviceUser::query()->create([
                'device_sn' => 'SYNC-SN-001',
                'employee_id' => $pin,
                'pin' => $pin,
                'name' => 'User '.$pin,
                'status' => 'active',
            ]);
        }

        Livewire::test(DeviceUserSyncPage::class)
            ->call('armPurgeInactive')
            ->call('purgeInactive')
            ->assertDispatched('toast');

        $this->assertDatabaseHas('device_user_change_tasks', [
            'erp_employee_id' => 102,
            'action' => 'delete',
        ]);

        $this->assertDatabaseMissing('device_user_change_tasks', [
            'erp_employee_id' => 101,
            'action' => 'delete',
        ]);
    }

    public function test_deleted_hikvision_users_are_not_counted_or_orphaned(): void
    {
        $device = $this->hikvisionDevice();

        HikvisionDeviceUser::query()->create([
            'device_id' => 'HK-1', 'employee_no' => '101', 'employee_id' => 101, 'name' => 'Active', 'status' => 'active',
        ]);
        HikvisionDeviceUser::query()->create([
            'device_id' => 'HK-1', 'employee_no' => '102', 'employee_id' => 102, 'name' => 'Removed', 'status' => 'deleted',
        ]);

        $service = app(DeviceUserSyncStatusService::class);

        // The badge counts this: 2 before the fix, 1 after.
        $this->assertCount(1, $service->deviceRoster($device));
        $this->assertSame([], $service->orphans($device, [101]));
        $this->assertSame(1, $device->hikvisionDevice->deviceUserCount());
    }

    public function test_a_hikvision_row_without_employee_id_is_matched_by_employee_no(): void
    {
        $device = $this->hikvisionDevice();

        // Imported from the terminal: employeeNo is the PIN, employee_id was
        // never populated. It must not be offered as a purge candidate.
        HikvisionDeviceUser::query()->create([
            'device_id' => 'HK-1',
            'employee_no' => '101',
            'employee_id' => null,
            'name' => 'Imported',
            'status' => 'active',
        ]);

        $service = app(DeviceUserSyncStatusService::class);

        $this->assertSame([], $service->orphans($device, [101]));
        // With employeeNo 101 not in the active set it is a real orphan.
        $this->assertCount(1, $service->orphans($device, [999]));
    }

    public function test_a_nameless_roster_row_shows_the_directory_name_without_claiming_device_confirmation(): void
    {
        $this->employee(101, 'Abdul Halim');
        $device = $this->hikvisionDevice();

        // A queued push whose ack never landed: sent_name is set, the
        // device-reported name is still null — the "— · PIN" row from the
        // production screenshot. The employee() helper sets emp_id to the
        // numeric id, so the directory display name reads "(101)".
        HikvisionDeviceUser::query()->create([
            'device_id' => 'HK-1',
            'employee_no' => '101',
            'employee_id' => 101,
            'name' => null,
            'sent_name' => 'Abdul Halim',
            'status' => 'pending',
        ]);

        $roster = app(DeviceUserSyncStatusService::class)->deviceRoster($device, [101]);

        $this->assertCount(1, $roster);
        $this->assertSame('Abdul Halim (101)', $roster[0]['name']);
        $this->assertSame('Abdul Halim (101)', $roster[0]['directory_name']);
        $this->assertSame('directory', $roster[0]['name_source']);
        // Display-only fallback: the device never confirmed, so no badge may
        // claim the name was applied.
        $this->assertSame('unknown', $roster[0]['name_state']);
        $this->assertTrue($roster[0]['in_erp']);
    }

    public function test_a_device_reported_name_wins_over_the_directory_fallback(): void
    {
        $this->employee(101, 'Abdul Halim');
        $device = $this->hikvisionDevice();

        HikvisionDeviceUser::query()->create([
            'device_id' => 'HK-1',
            'employee_no' => '101',
            'employee_id' => 101,
            'name' => 'Abdul Halim (101)',
            'sent_name' => 'Abdul Halim (101)',
            'status' => 'active',
        ]);

        $roster = app(DeviceUserSyncStatusService::class)->deviceRoster($device, [101]);

        $this->assertSame('Abdul Halim (101)', $roster[0]['name']);
        $this->assertSame('device', $roster[0]['name_source']);
        $this->assertSame('applied', $roster[0]['name_state']);
    }

    public function test_purge_inactive_marks_hikvision_users_deleted(): void
    {
        $this->appUser();
        $this->employee(101, 'Active One');
        $this->employee(102, 'Gone Two', ErpEmployee::STATUS_TERMINATED);
        $device = $this->hikvisionDevice();

        foreach ([101, 102] as $pin) {
            HikvisionDeviceUser::query()->create([
                'device_id' => 'HK-1',
                'employee_no' => (string) $pin,
                'employee_id' => $pin,
                'name' => 'User '.$pin,
                'status' => 'active',
            ]);
        }

        Livewire::test(DeviceUserSyncPage::class)
            ->call('armPurgeInactive')
            ->call('purgeInactive')
            ->assertDispatched('toast');

        $this->assertDatabaseHas('hikvision_device_users', [
            'device_id' => 'HK-1',
            'employee_no' => '102',
            'status' => 'deleted',
        ]);
        $this->assertCount(1, app(DeviceUserSyncStatusService::class)->deviceRoster($device));
    }

    private function hikvisionDevice(): AttendanceDevice
    {
        $device = AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_sn' => 'HK-SN-1',
            'device_identifier' => 'HK-SN-1',
            'device_name' => 'Hikvision Test',
            'sector_id' => 1,
            'status' => 'approved',
        ]);

        HikvisionDevice::query()->create([
            'attendance_device_id' => $device->id,
            'device_id' => 'HK-1',
            'serial_no' => 'HK-SN-1',
            'status' => 'registered',
            'last_seen_at' => now(),
        ]);

        return $device;
    }

    public function test_a_requeued_hikvision_row_returns_to_pending(): void
    {
        $device = $this->hikvisionDevice();

        HikvisionDeviceUser::query()->create([
            'device_id' => 'HK-1', 'employee_no' => '101', 'employee_id' => 101, 'name' => 'Back', 'status' => 'deleted',
        ]);

        app(HikvisionUserSyncAdapter::class)->push($device, 101, 'Back Again');

        $this->assertSame('pending', HikvisionDeviceUser::query()->where('employee_no', '101')->value('status'));
    }

    public function test_an_open_delete_is_not_undone_by_a_user_list_reply(): void
    {
        $device = $this->hikvisionDevice();
        $profile = $device->hikvisionDevice;

        HikvisionDeviceUser::query()->create([
            'device_id' => 'HK-1', 'employee_no' => '202', 'employee_id' => 202, 'name' => 'Gone', 'status' => 'deleted',
        ]);
        HikvisionDeviceUser::query()->create([
            'device_id' => 'HK-1', 'employee_no' => '303', 'employee_id' => 303, 'name' => 'Readded on device', 'status' => 'deleted',
        ]);

        // Only 202 has a delete in flight.
        app(HikvisionCommandQueue::class)->queueUserDelete($profile, '202');

        $ingest = app(HikvisionPersonIngestionService::class);
        $ingest->ingestUserInfo($profile, ['employeeNo' => '202', 'name' => 'Gone']);
        $ingest->ingestUserInfo($profile, ['employeeNo' => '303', 'name' => 'Readded on device']);

        // Still being removed: the terminal just has not applied it yet.
        $this->assertSame('deleted', HikvisionDeviceUser::query()->where('employee_no', '202')->value('status'));
        // No delete in flight, so the terminal's word wins.
        $this->assertSame('active', HikvisionDeviceUser::query()->where('employee_no', '303')->value('status'));
    }

    public function test_purge_never_deletes_an_active_employee_hidden_by_the_sector_filter(): void
    {
        $this->appUser();
        $this->employee(101, 'Sector One', ErpEmployee::STATUS_APPROVED, 1);
        $this->employee(202, 'Sector Two', ErpEmployee::STATUS_APPROVED, 2);
        $this->zktecoDevice();

        foreach ([101, 202] as $pin) {
            ZktecoDeviceUser::query()->create([
                'device_sn' => 'SYNC-SN-001', 'pin' => $pin, 'employee_id' => $pin, 'name' => 'User '.$pin, 'status' => 'active',
            ]);
        }

        Livewire::test(DeviceUserSyncPage::class)
            ->set('sector_id', 1)
            ->call('armPurgeInactive')
            ->call('purgeInactive');

        // 202 is active in the ERP, merely outside the page's sector filter.
        $this->assertNotNull(ZktecoDeviceUser::query()->where('pin', 202)->first());
    }

    public function test_an_incremental_sync_requeues_a_present_user_owed_their_face(): void
    {
        // The roster says the terminal holds the user, and the stored name
        // already matches, so the old roster-presence rule skipped them —
        // even though no face was ever acked. The face must still be sent.
        $device = $this->hikvisionDevice();
        $this->employee(101, 'Face Owing');

        HikvisionDeviceUser::query()->create([
            'device_id' => 'HK-1', 'employee_no' => '101', 'employee_id' => 101,
            'name' => 'Face Owing (101)', 'status' => 'active',
        ]);

        DeviceUserTemplate::query()->create([
            'employee_id' => 101,
            'vendor' => 'hikvision',
            'credential_type' => 'face',
            'finger_id' => 0,
            'template' => 'FACE-JPEG-BASE64',
            'template_hash' => hash('sha256', 'FACE-JPEG-BASE64'),
            'captured_at' => now()->subHour(),
        ]);

        $result = app(DeviceUserSyncService::class)->syncEmployees([101], [$device->id]);

        $this->assertSame(1, $result['queued'], 'A present user owed their face must be re-queued by an incremental run.');
        $this->assertSame(0, $result['skipped']);
        $this->assertTrue(
            HikvisionDeviceCommand::query()
                ->where('device_id', 'HK-1')
                ->where('employee_no', '101')
                ->whereIn('command_type', ['face_setup', 'face_modify'])
                ->exists(),
            'The owed face must actually be queued for the terminal.'
        );
    }

    public function test_an_incremental_sync_skips_a_user_whose_face_was_acked_after_capture(): void
    {
        $device = $this->hikvisionDevice();
        $this->employee(101, 'Face Delivered');

        HikvisionDeviceUser::query()->create([
            'device_id' => 'HK-1', 'employee_no' => '101', 'employee_id' => 101,
            'name' => 'Face Delivered (101)', 'status' => 'active',
        ]);

        DeviceUserTemplate::query()->create([
            'employee_id' => 101,
            'vendor' => 'hikvision',
            'credential_type' => 'face',
            'finger_id' => 0,
            'template' => 'FACE-JPEG-BASE64',
            'template_hash' => hash('sha256', 'FACE-JPEG-BASE64'),
            'captured_at' => now()->subHours(2),
        ]);

        HikvisionDeviceCommand::query()->create([
            'device_id' => 'HK-1',
            'employee_no' => '101',
            'command_type' => 'face_setup',
            'uuid' => 'face-acked-uuid',
            'url' => '/ISAPI/AccessControl/FDLib/FDSetUp?format=json',
            'data_format' => 'multipart',
            'status' => 'acked',
            'acked_at' => now()->subHour(),
        ]);

        $result = app(DeviceUserSyncService::class)->syncEmployees([101], [$device->id]);

        $this->assertSame(0, $result['queued'], 'The current face was already delivered; nothing may be re-queued.');
        $this->assertSame(1, $result['skipped']);
    }

    public function test_an_incremental_sync_skips_a_present_user_without_a_face_template(): void
    {
        // No template held for the employee: the pre-existing behaviour must
        // be preserved exactly — a present, correctly named user is skipped.
        $device = $this->hikvisionDevice();
        $this->employee(101, 'No Face Held');

        HikvisionDeviceUser::query()->create([
            'device_id' => 'HK-1', 'employee_no' => '101', 'employee_id' => 101,
            'name' => 'No Face Held (101)', 'status' => 'active',
        ]);

        $result = app(DeviceUserSyncService::class)->syncEmployees([101], [$device->id]);

        $this->assertSame(0, $result['queued']);
        $this->assertSame(1, $result['skipped']);
    }

    public function test_an_incremental_sync_requeues_a_present_zkteco_user_whose_face_write_failed(): void
    {
        $device = $this->zktecoDevice();
        $this->employee(101, 'Zk Face Owing');

        ZktecoDeviceUser::query()->create([
            'device_sn' => 'SYNC-SN-001', 'pin' => 101, 'employee_id' => 101,
            'name' => 'Zk Face Owing (101)', 'status' => 'active',
        ]);

        DeviceUserTemplate::query()->create([
            'employee_id' => 101,
            'vendor' => 'zkteco',
            'credential_type' => 'face',
            'finger_id' => 0,
            'template' => 'ZK-FACE-TEMPLATE',
            'template_hash' => hash('sha256', 'ZK-FACE-TEMPLATE'),
            'captured_at' => now()->subHour(),
        ]);

        // The last face write failed (ZKTeco settles expiry as 'failed', and
        // the mirror was never written), so the terminal is owed the face.
        ZktecoDeviceCommand::query()->create([
            'device_sn' => 'SYNC-SN-001',
            'pin' => 101,
            'channel' => 'getrequest',
            'command_template' => "C:{CMDID}:DATA UPDATE biophoto\tPin=101\tContent=STALE-FACE",
            'status' => 'failed',
            'acknowledged_at' => now()->subMinutes(30),
        ]);

        $result = app(DeviceUserSyncService::class)->syncEmployees([101], [$device->id]);

        $this->assertSame(1, $result['queued'], 'A failed latest face command must heal on the next incremental run.');
        $this->assertSame(0, $result['skipped']);
        $this->assertTrue(
            ZktecoDeviceCommand::query()
                ->where('device_sn', 'SYNC-SN-001')
                ->where('pin', 101)
                ->where('command_template', 'like', '%DATA UPDATE biophoto%')
                ->where('status', 'pending')
                ->exists(),
            'The re-queued run must queue a fresh face command.'
        );
    }

    private function appUser(): void
    {
        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $this->actingAs($user);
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
