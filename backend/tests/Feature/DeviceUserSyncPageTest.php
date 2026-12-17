<?php

namespace Tests\Feature;

use App\Jobs\SyncDeviceUsersJob;
use App\Livewire\Devices\DeviceUserSyncPage;
use App\Models\AttendanceDevice;
use App\Models\DeviceUserTemplate;
use App\Models\ErpEmployee;
use App\Models\ErpSector;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;
use App\Models\User;
use App\Models\ZktecoDeviceCommand;
use App\Models\ZktecoDeviceUser;
use App\Services\Devices\DeviceUserSyncProgress;
use App\Services\Devices\DeviceUserSyncService;
use App\Services\Devices\DeviceUserSyncStatusService;
use App\Support\Devices\DeviceUserSyncStatus;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class DeviceUserSyncPageTest extends TestCase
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
            'devices.sync.model_propagation' => true,
        ]);
    }

    public function test_status_tone_and_rollup_vocabulary(): void
    {
        $this->assertSame('Synced', DeviceUserSyncStatus::label(DeviceUserSyncStatus::ACKED));
        $this->assertSame('danger', DeviceUserSyncStatus::tone(DeviceUserSyncStatus::FAILED));
        $this->assertSame(
            DeviceUserSyncStatus::ACKED,
            DeviceUserSyncStatus::rollUp([DeviceUserSyncStatus::ACKED, DeviceUserSyncStatus::ACKED]),
        );
        $this->assertSame(
            DeviceUserSyncStatus::FAILED,
            DeviceUserSyncStatus::rollUp([DeviceUserSyncStatus::ACKED, DeviceUserSyncStatus::FAILED]),
        );
        $this->assertSame(
            DeviceUserSyncStatus::ACKED,
            DeviceUserSyncStatus::rollUp([DeviceUserSyncStatus::ACKED, DeviceUserSyncStatus::UNSUPPORTED]),
        );
    }

    public function test_page_lists_employees_and_devices_side_by_side(): void
    {
        $this->appUser();
        $this->employee(101, 'Rahim Uddin');
        $this->zktecoDevice();

        Livewire::test(DeviceUserSyncPage::class)
            ->assertOk()
            ->assertSee('ERP employees')
            ->assertSee('Registered on devices')
            ->assertSee('Rahim Uddin (101)')
            ->assertSee('Sync Test Device');
    }

    public function test_device_row_shows_its_assigned_sector_beside_the_serial(): void
    {
        $this->appUser();
        ErpSector::query()->create(['id' => 1, 'sector_code' => 1, 'name' => 'Head Office']);
        $this->zktecoDevice();

        Livewire::test(DeviceUserSyncPage::class)
            ->assertOk()
            ->assertSee('Sync Test Device')
            ->assertSee('Head Office');
    }

    public function test_the_device_display_name_carries_the_employee_ids(): void
    {
        $employee = new ErpEmployee(['erp_employee_id' => 94, 'emp_id' => 'emp-193', 'name' => 'Abu Hanif']);

        // The emp code is shown as a plain number, without the emp- prefix.
        $this->assertSame('Abu Hanif (193)', $employee->deviceDisplayName());

        // Without an emp code the internal employee id is used instead.
        $employee->emp_id = null;
        $this->assertSame('Abu Hanif (94)', $employee->deviceDisplayName());
    }

    public function test_searching_the_bare_employee_number_finds_the_employee(): void
    {
        $this->appUser();
        $this->employee(101, 'Abdul Karim');
        ErpEmployee::query()->whereKey(101)->update(['emp_id' => 'emp-233']);
        $this->zktecoDevice();

        Livewire::test(DeviceUserSyncPage::class)
            ->set('employee_search', '233')
            ->assertSee('Abdul Karim (233)');
    }

    public function test_a_roster_row_the_device_did_not_really_rename_shows_not_applied(): void
    {
        $this->appUser();
        $this->employee(101, 'Rahim Uddin');
        $this->zktecoDevice();

        ZktecoDeviceUser::query()->create([
            'device_sn' => 'SYNC-SN-001',
            'employee_id' => 101,
            'pin' => 101,
            'name' => 'Rahim Uddin (#101 · 101)',
            'sent_name' => 'Rahim Uddin (101)',
            'status' => 'active',
        ]);

        Livewire::test(DeviceUserSyncPage::class)
            ->call('expandDevice', AttendanceDevice::query()->value('id'))
            ->assertSee('Not applied')
            ->assertSee('sent: Rahim Uddin (101)');
    }

    public function test_selecting_employees_loads_the_per_device_matrix(): void
    {
        $this->appUser();
        $this->employee(101, 'Rahim Uddin');
        $device = $this->zktecoDevice();

        ZktecoDeviceCommand::query()->create([
            'device_sn' => 'SYNC-SN-001',
            'pin' => 101,
            'channel' => 'getrequest',
            'command_template' => 'C:{CMDID}:DATA UPDATE user	Pin=101	CardNo=1234	Password=9999',
            'status' => 'acked',
            'acknowledged_at' => now(),
        ]);

        Livewire::test(DeviceUserSyncPage::class)
            ->set('selectedEmployees', [101])
            ->assertSee('Sync condition')
            ->assertSee('Rahim Uddin')
            ->assertSee('Synced');
    }

    public function test_start_sync_dispatches_the_bulk_job(): void
    {
        Queue::fake();

        $this->appUser();
        $this->employee(101, 'Rahim Uddin');
        $device = $this->zktecoDevice();

        Livewire::test(DeviceUserSyncPage::class)
            ->set('selectedEmployees', [101])
            ->set('selectedDevices', [$device->id])
            ->call('startSync')
            ->assertDispatched('toast');

        Queue::assertPushed(SyncDeviceUsersJob::class, function (SyncDeviceUsersJob $job) use ($device): bool {
            return $job->employeeIds === [101]
                && $job->deviceIds === [$device->id]
                && ($job->options['mode'] ?? '') === 'selected';
        });
    }

    public function test_start_sync_all_requires_the_armed_confirmation(): void
    {
        Queue::fake();

        $this->appUser();
        $this->employee(101, 'Rahim Uddin');
        $this->zktecoDevice();

        $component = Livewire::test(DeviceUserSyncPage::class)
            ->call('armSyncAll')
            ->assertSet('confirmAll', true)
            ->call('cancelSyncAll')
            ->assertSet('confirmAll', false);

        Queue::assertNothingPushed();

        $component->call('armSyncAll')->call('startSyncAll')->assertSet('confirmAll', false);

        Queue::assertPushed(SyncDeviceUsersJob::class, fn (SyncDeviceUsersJob $job): bool => ($job->options['mode'] ?? '') === 'all'
            && ($job->options['force'] ?? false) === true);
    }

    public function test_start_sync_without_selection_warns_and_dispatches_nothing(): void
    {
        Queue::fake();
        $this->appUser();

        // No employee is selected, so startSync must refuse before it looks for
        // devices — even when an approved device exists.
        $this->zktecoDevice();

        Livewire::test(DeviceUserSyncPage::class)
            ->call('startSync')
            ->assertSet('statusTone', 'warning')
            ->assertDispatched('toast');

        Queue::assertNothingPushed();
    }

    public function test_harvest_biometrics_queues_zkteco_biometric_query(): void
    {
        $this->appUser();
        $device = $this->zktecoDevice();

        Livewire::test(DeviceUserSyncPage::class)
            ->set('selectedDevices', [$device->id])
            ->call('harvestBiometrics')
            ->assertDispatched('toast');

        $templates = ZktecoDeviceCommand::query()->pluck('command_template')->all();
        $found = false;
        foreach ($templates as $template) {
            if (str_contains($template, 'tablename=biodata') || str_contains($template, 'tablename=biophoto')) {
                $found = true;
                break;
            }
        }

        $this->assertTrue($found, 'Expected a biodata/biophoto query to be queued.');
    }

    public function test_progress_snapshot_tracks_the_run(): void
    {
        $progress = app(DeviceUserSyncProgress::class);

        $progress->start(2, 3, 'selected');
        $this->assertTrue($progress->isActive());

        $progress->stage('queue_users', 3, 6);
        $snapshot = $progress->snapshot();
        $this->assertGreaterThan(0, $snapshot['overall_percent']);
        $this->assertLessThan(100, $snapshot['overall_percent']);

        $progress->finish('done');
        $this->assertSame(100, $progress->snapshot()['overall_percent']);
        $this->assertFalse($progress->isActive());
    }

    public function test_hikvision_device_row_is_rendered_for_the_matrix(): void
    {
        $this->appUser();
        $this->employee(101, 'Rahim Uddin');

        $device = AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_sn' => 'HK-SN-1',
            'device_identifier' => 'HK-SN-1',
            'device_name' => 'Hikvision Gate',
            'sector_id' => 1,
            'status' => 'approved',
            'model' => 'DS-K1T341',
        ]);

        HikvisionDevice::query()->create([
            'attendance_device_id' => $device->id,
            'device_id' => 'HKDEV-1',
            'serial_no' => 'HK-SN-1',
        ]);

        HikvisionDeviceCommand::query()->create([
            'device_id' => 'HKDEV-1',
            'employee_no' => '101',
            'command_type' => 'user_setup',
            'uuid' => 'uuid-1',
            'url' => '/ISAPI/AccessControl/UserInfo/SetUp',
            'data_format' => 'json',
            'status' => 'acked',
            'acked_at' => now(),
        ]);

        Livewire::test(DeviceUserSyncPage::class)
            ->set('selectedEmployees', [101])
            ->assertSee('Hikvision Gate')
            ->assertSee('DS-K1T341');
    }

    public function test_diagnose_selected_heals_a_stale_hikvision_registry_link(): void
    {
        $this->appUser();

        $attendance = AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_sn' => 'GR-DIAG-1',
            'device_identifier' => 'GR-DIAG-1',
            'device_name' => 'Hikvision Diag',
            'sector_id' => 1,
            'status' => 'approved',
            'model' => 'DS-K1T',
        ]);

        $hikvision = HikvisionDevice::query()->create([
            'device_id' => 'GR-DIAG-1',
            'serial_no' => 'GR-DIAG-1',
            'attendance_device_id' => null,
            'status' => 'registered',
        ]);

        $component = Livewire::test(DeviceUserSyncPage::class)
            ->set('selectedDevices', [$attendance->id])
            ->call('diagnoseSelectedDevices')
            ->assertSet('deviceDiagnoses.0.device_id', 'GR-DIAG-1');

        // The page's own render already resolves the device, so the action may
        // see a link that was healed a moment earlier: either state means the
        // terminal is now linked.
        $this->assertContains($component->get('deviceDiagnoses')[0]['link'], ['ok', 'healed']);

        $this->assertSame(
            (int) $attendance->id,
            (int) $hikvision->fresh()->attendance_device_id,
            'Diagnosing a selected terminal must repair its registry link.'
        );
    }

    public function test_diagnose_selected_reports_a_terminal_without_a_registry_row(): void
    {
        $this->appUser();

        $attendance = AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_sn' => 'GR-DIAG-2',
            'device_identifier' => 'GR-DIAG-2',
            'device_name' => 'Hikvision Drifted',
            'sector_id' => 1,
            'status' => 'approved',
            'model' => 'DS-K1T',
        ]);

        Livewire::test(DeviceUserSyncPage::class)
            ->set('selectedDevices', [$attendance->id])
            ->call('diagnoseSelectedDevices')
            ->assertSet('deviceDiagnoses.0.link', 'no_hikvision_row')
            ->assertSet('deviceDiagnoses.0.verdict', 'No Hikvision registry row');
    }

    public function test_diagnose_selected_skips_non_hikvision_devices(): void
    {
        $this->appUser();
        $device = $this->zktecoDevice();

        Livewire::test(DeviceUserSyncPage::class)
            ->set('selectedDevices', [$device->id])
            ->call('diagnoseSelectedDevices')
            ->assertSet('deviceDiagnoses.0.link', 'not_hikvision')
            ->assertSet('deviceDiagnoses.0.verdict', 'Not a Hikvision terminal');
    }

    public function test_an_incremental_sync_re_queues_a_user_whose_name_changed(): void
    {
        $this->appUser();
        $this->employee(101, 'Abu Hanif');
        $device = $this->zktecoDevice();

        // The terminal already holds the user, under the pre-rename name.
        ZktecoDeviceUser::query()->create([
            'device_sn' => 'SYNC-SN-001',
            'employee_id' => 101,
            'pin' => '101',
            'name' => 'Abu Hanif',
            'status' => 'active',
        ]);

        // Incremental run (force = false): the plain name is stale, so the pair
        // must be re-queued with the id-concatenated name.
        $result = app(DeviceUserSyncService::class)->syncEmployees([101], [$device->id]);

        $this->assertSame(1, $result['queued'], 'A renamed user must be re-pushed by an incremental run.');
        $this->assertSame(0, $result['skipped']);

        $this->assertDatabaseHas('zkteco_device_users', [
            'device_sn' => 'SYNC-SN-001',
            'pin' => 101,
            'name' => 'Abu Hanif (101)',
        ]);
    }

    public function test_an_incremental_sync_leaves_an_up_to_date_user_alone(): void
    {
        $this->appUser();
        $this->employee(102, 'Up To Date');
        $device = $this->zktecoDevice();

        ZktecoDeviceUser::query()->create([
            'device_sn' => 'SYNC-SN-001',
            'employee_id' => 102,
            'pin' => '102',
            'name' => 'Up To Date (102)',
            'status' => 'active',
        ]);

        $result = app(DeviceUserSyncService::class)->syncEmployees([102], [$device->id]);

        $this->assertSame(0, $result['queued']);
        $this->assertSame(1, $result['skipped']);
    }

    public function test_selected_sync_only_queues_users_the_terminal_does_not_hold(): void
    {
        $this->appUser();
        $this->employee(101, 'Held User');
        $this->employee(102, 'Missing User');

        $device = $this->zktecoDevice();

        ZktecoDeviceUser::query()->create([
            'device_sn' => 'SYNC-SN-001',
            'employee_id' => 101,
            'pin' => '101',
            // Already holds the current display name, so it needs no re-push.
            'name' => 'Held User (101)',
            'status' => 'active',
        ]);

        $result = app(DeviceUserSyncService::class)->syncEmployees([101, 102], [$device->id]);

        $this->assertSame(1, $result['queued'], 'Only the user the terminal does not hold is queued.');
        $this->assertSame(1, $result['skipped'], 'The user already on the terminal is counted, not silently dropped.');
        $this->assertSame(0, $result['failed']);
    }

    public function test_a_hikvision_terminal_without_a_registry_row_is_reported_once(): void
    {
        $this->appUser();
        $this->employee(101, 'One');
        $this->employee(102, 'Two');

        $attendance = AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_sn' => 'GR-MISSING',
            'device_identifier' => 'GR-MISSING',
            'device_name' => 'Hikvision Missing',
            'sector_id' => 1,
            'status' => 'approved',
            'model' => 'DS-K1T',
        ]);

        $result = app(DeviceUserSyncService::class)->syncEmployees([101, 102], [$attendance->id]);

        $this->assertSame(0, $result['queued']);
        $this->assertSame(0, $result['failed'], 'An unreachable terminal must not fail one pair per employee.');
        $this->assertSame(2, $result['skipped']);
        $this->assertCount(1, $result['unreachable_devices']);
    }

    public function test_dispatching_records_a_queued_run_before_a_worker_picks_it_up(): void
    {
        $this->appUser();
        Queue::fake();
        $this->employee(101, 'Solo User');
        $this->zktecoDevice();

        Livewire::test(DeviceUserSyncPage::class)->call('startSyncAll');

        $snapshot = app(DeviceUserSyncProgress::class)->snapshot();

        $this->assertSame('queued', $snapshot['stage'], 'The page must show a queued run, not idle, until a worker starts it.');
        $this->assertTrue($snapshot['active']);
        $this->assertSame(1, $snapshot['total']);
    }

    public function test_the_biometric_panel_reports_captured_templates_and_peer_delivery(): void
    {
        $this->appUser();
        $this->employee(101, 'Rahim Uddin');

        $source = $this->zktecoDevice();
        $peer = AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_sn' => 'PEER-SN-002',
            'device_identifier' => 'PEER-SN-002',
            'device_name' => 'Peer Terminal',
            'sector_id' => 1,
            'status' => 'approved',
            'model' => 'F18',
        ]);

        DeviceUserTemplate::query()->create([
            'employee_id' => 101,
            'vendor' => 'zkteco',
            'credential_type' => 'fingerprint',
            'finger_id' => 3,
            'template_hash' => str_repeat('a', 64),
            'source_device_id' => $source->id,
            'captured_at' => now(),
        ]);

        $panel = app(DeviceUserSyncStatusService::class)
            ->biometricPanel([101], collect([$source, $peer]));

        $this->assertSame(1, $panel['totals']['fingerprint']);
        $this->assertSame(0, $panel['totals']['face']);

        $row = $panel['rows'][0];
        $this->assertSame(1, $row['finger_count']);
        $this->assertSame([3], $row['finger_ids']);
        $this->assertSame('zkteco', $row['captured_vendor']);
        // The peer is same vendor + same model, so it is listed with a state.
        $this->assertCount(1, $row['peers']);
        $this->assertArrayHasKey('state', $row['peers'][0]);
    }

    public function test_the_biometric_panel_names_why_a_device_is_not_a_peer(): void
    {
        $this->appUser();
        $this->employee(101, 'Rahim Uddin');
        $source = $this->zktecoDevice();

        $hk = AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_sn' => 'GR-SN-003',
            'device_identifier' => 'GR-SN-003',
            'device_name' => 'Hikvision Peer',
            'sector_id' => 1,
            'status' => 'approved',
            'model' => 'DS-K1T343EFWX',
        ]);

        DeviceUserTemplate::query()->create([
            'employee_id' => 101,
            'vendor' => 'zkteco',
            'credential_type' => 'face',
            'finger_id' => 0,
            'template_hash' => str_repeat('b', 64),
            'source_device_id' => $source->id,
            'captured_at' => now(),
        ]);

        $panel = app(DeviceUserSyncStatusService::class)->biometricPanel([101], collect([$source, $hk]));
        $row = $panel['rows'][0];

        // A different vendor can never receive this template; say so explicitly.
        $this->assertSame([], $row['peers']);
        $this->assertSame(1, $row['excluded']['vendor-mismatch'] ?? 0);
    }

    public function test_the_biometric_panel_is_empty_without_a_selection(): void
    {
        $this->appUser();
        $device = $this->zktecoDevice();

        $panel = app(DeviceUserSyncStatusService::class)->biometricPanel([], collect([$device]));

        $this->assertSame([], $panel['rows']);
        $this->assertSame([], $panel['totals']);
    }

    public function test_selecting_employees_loads_the_biometric_panel_on_the_page(): void
    {
        $this->appUser();
        $this->employee(101, 'Rahim Uddin');
        $device = $this->zktecoDevice();

        DeviceUserTemplate::query()->create([
            'employee_id' => 101,
            'vendor' => 'zkteco',
            'credential_type' => 'face',
            'finger_id' => 0,
            'template_hash' => str_repeat('c', 64),
            'source_device_id' => $device->id,
            'captured_at' => now(),
        ]);

        Livewire::test(DeviceUserSyncPage::class)
            ->set('selectedEmployees', [101])
            ->assertSee('Biometric condition')
            ->assertSee('face ×1')
            ->assertSee('no same-model peer');
    }

    public function test_face_capture_reaches_only_devices_of_the_anchor_model(): void
    {
        // A face captured for one model used to be pushed to every approved
        // Hikvision terminal, including models that cannot load it.
        $this->appUser();
        $this->employee(101, 'Rahim Uddin');
        $sameModel = $this->hikvisionDevice('HK-A', 'DS-K1T343EFWX');
        $otherModel = $this->hikvisionDevice('HK-B', 'DS-K1T341');

        $dataUrl = 'data:image/jpeg;base64,'.base64_encode("\xFF\xD8\xFF\x00FACE");

        Livewire::test(DeviceUserSyncPage::class)
            ->set('selectedEmployees', [101])
            ->set('selectedDevices', [$sameModel->id, $otherModel->id])
            ->call('startFaceCapture', 101)
            ->set('faceCaptureDeviceId', $sameModel->id)
            ->call('saveCapturedFace', 101, $dataUrl);

        $this->assertTrue(
            HikvisionDeviceCommand::query()
                ->where('device_id', 'HK-A')
                ->where('command_type', 'face_setup')
                ->exists(),
            'The terminal of the anchor model must receive the face.'
        );
        $this->assertFalse(
            HikvisionDeviceCommand::query()->where('device_id', 'HK-B')->exists(),
            'A terminal of a different model must not receive it.'
        );
        $this->assertDatabaseHas('device_user_templates', [
            'employee_id' => 101,
            'vendor' => 'hikvision',
            'credential_type' => 'face',
            'source_device_id' => $sameModel->id,
        ]);
    }

    public function test_face_capture_refuses_to_guess_when_several_models_are_in_scope(): void
    {
        $this->appUser();
        $this->employee(101, 'Rahim Uddin');
        $this->hikvisionDevice('HK-C', 'DS-K1T343EFWX');
        $this->hikvisionDevice('HK-D', 'DS-K1T341');

        $dataUrl = 'data:image/jpeg;base64,'.base64_encode("\xFF\xD8\xFF\x00FACE");

        Livewire::test(DeviceUserSyncPage::class)
            ->set('selectedEmployees', [101])
            ->call('startFaceCapture', 101)
            ->call('saveCapturedFace', 101, $dataUrl)
            ->assertSet('statusTone', 'warning');

        $this->assertSame(0, HikvisionDeviceCommand::query()->count(), 'Nothing may be queued without a chosen model.');
        $this->assertDatabaseMissing('device_user_templates', [
            'employee_id' => 101,
            'vendor' => 'hikvision',
            'credential_type' => 'face',
        ]);
    }

    public function test_the_capture_dialog_keeps_the_terminal_selector_inside_the_card(): void
    {
        // Regression: the selector used to be a sibling of the camera card, so
        // clicking it was a click *outside* @click.outside="close()" and the
        // dialog closed on the first attempt to pick a terminal.
        $this->appUser();
        $this->employee(101, 'Rahim Uddin');
        $this->hikvisionDevice('HK-E', 'DS-K1T343EFWX');

        $html = Livewire::test(DeviceUserSyncPage::class)
            ->set('selectedEmployees', [101])
            ->call('startFaceCapture', 101)
            ->html();

        $this->assertStringNotContainsString('@click.outside', $html, 'The card must not close on outside clicks.');
        $this->assertStringContainsString('@click.self="close()"', $html, 'Only the backdrop closes the dialog.');

        // The select is bound to Alpine, never to Livewire: a round-trip here
        // re-renders while the camera stream is live.
        $this->assertStringContainsString('x-model="deviceId"', $html);
        $this->assertStringNotContainsString('wire:model.live="faceCaptureDeviceId"', $html);

        // Every option carries its own reach, so the preview needs no request.
        $this->assertStringContainsString('data-target-count=', $html);
    }

    public function test_the_chosen_terminal_selects_the_anchor(): void
    {
        $this->appUser();
        $this->employee(101, 'Rahim Uddin');
        $sameModel = $this->hikvisionDevice('HK-F', 'DS-K1T343EFWX');
        $otherModel = $this->hikvisionDevice('HK-G', 'DS-K1T341');

        $dataUrl = 'data:image/jpeg;base64,'.base64_encode("\xFF\xD8\xFF\x00FACE");

        Livewire::test(DeviceUserSyncPage::class)
            ->set('selectedEmployees', [101])
            ->call('startFaceCapture', 101)
            // The dialog sends the chosen id as a third argument.
            ->call('saveCapturedFace', 101, $dataUrl, $sameModel->id);

        $this->assertTrue(
            HikvisionDeviceCommand::query()->where('device_id', 'HK-F')->where('command_type', 'face_setup')->exists()
        );
        $this->assertFalse(HikvisionDeviceCommand::query()->where('device_id', 'HK-G')->exists());
    }

    public function test_a_forged_terminal_outside_the_scope_cannot_receive_the_face(): void
    {
        $this->appUser();
        $this->employee(101, 'Rahim Uddin');
        $inScope = $this->hikvisionDevice('HK-H', 'DS-K1T343EFWX');
        $outOfScope = $this->hikvisionDevice('HK-I', 'DS-K1T343EFWX');

        $dataUrl = 'data:image/jpeg;base64,'.base64_encode("\xFF\xD8\xFF\x00FACE");

        Livewire::test(DeviceUserSyncPage::class)
            ->set('selectedEmployees', [101])
            ->set('selectedDevices', [$inScope->id])
            ->call('startFaceCapture', 101)
            ->call('saveCapturedFace', 101, $dataUrl, $outOfScope->id);

        $this->assertSame(0, HikvisionDeviceCommand::query()->count(), 'An out-of-scope id must not queue anything.');
    }

    private function hikvisionDevice(string $deviceId, ?string $model): AttendanceDevice
    {
        $attendance = AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_sn' => $deviceId,
            'device_identifier' => $deviceId,
            'device_name' => 'HK '.$deviceId,
            'sector_id' => 1,
            'status' => 'approved',
            'model' => $model,
        ]);

        HikvisionDevice::query()->create([
            'attendance_device_id' => $attendance->id,
            'device_id' => $deviceId,
            'serial_no' => $deviceId,
            'status' => 'registered',
        ]);

        return $attendance;
    }

    private function appUser(): User
    {
        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $this->actingAs($user);

        return $user;
    }

    private function employee(int $id, string $name): ErpEmployee
    {
        return ErpEmployee::query()->create([
            'erp_employee_id' => $id,
            'emp_id' => (string) $id,
            'pin' => (string) $id,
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
