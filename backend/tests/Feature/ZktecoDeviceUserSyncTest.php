<?php

namespace Tests\Feature;

use App\Livewire\Zkteco\ZktecoDashboardPage;
use App\Models\AttendanceDevice;
use App\Models\ErpEmployee;
use App\Models\User;
use App\Models\ZktecoDeviceCommand;
use App\Models\ZktecoDeviceUser;
use App\Services\Devices\DeviceUserSyncService;
use App\Services\ZKTeco\DeviceCommandQueue;
use App\Services\ZKTeco\ZktecoDeviceUserImportService;
use App\Support\Devices\DeviceSafeName;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ZktecoDeviceUserSyncTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_SN = 'SYNC-SN-001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        config([
            'zkteco.dashboard.auto_queue_user_queries' => false,
            'zkteco.dashboard.user_sync_include_userinfo_query' => true,
            'zkteco.command_poll_fallback_enabled' => false,
        ]);
    }

    public function test_queue_users_query_only_queues_read_only_commands(): void
    {
        app(DeviceCommandQueue::class)->queueUsersQuery(self::DEVICE_SN);

        $this->assertDatabaseHas('zkteco_device_commands', [
            'device_sn' => self::DEVICE_SN,
            'status' => 'pending',
        ]);

        $templates = ZktecoDeviceCommand::query()
            ->where('device_sn', self::DEVICE_SN)
            ->pluck('command_template')
            ->all();

        $this->assertNotEmpty($templates);
        foreach ($templates as $template) {
            $this->assertTrue(
                str_contains($template, 'DATA QUERY tablename=user')
                || str_contains($template, 'DATA QUERY USERINFO')
            );
            $this->assertStringNotContainsString('DATA UPDATE', $template);
            $this->assertStringNotContainsString('DATA DELETE', $template);
            $this->assertStringNotContainsString('DELETE USER', $template);
        }
    }

    public function test_force_queue_supersedes_sent_user_query_and_queues_fresh_commands(): void
    {
        ZktecoDeviceCommand::query()->create([
            'device_sn' => self::DEVICE_SN,
            'channel' => 'getrequest',
            'command_template' => 'C:{CMDID}:'.DeviceCommandQueue::USER_TABLE_QUERY,
            'cmd_id' => 99901,
            'status' => 'sent',
            'sent_at' => now(),
        ]);

        $queued = app(DeviceCommandQueue::class)->forceQueueUsersQuery(self::DEVICE_SN);

        $this->assertTrue($queued);
        $this->assertDatabaseHas('zkteco_device_commands', [
            'device_sn' => self::DEVICE_SN,
            'status' => 'failed',
            'ack_payload' => '[superseded-by-manual-sync]',
        ]);
        $this->assertGreaterThan(
            1,
            ZktecoDeviceCommand::query()
                ->where('device_sn', self::DEVICE_SN)
                ->where('status', 'pending')
                ->count()
        );
    }

    public function test_end_to_end_import_from_querydata(): void
    {
        $this->createApprovedDevice(sectorId: 7);

        app(DeviceCommandQueue::class)->queueUsersQuery(self::DEVICE_SN);

        $response = $this->get('/iclock/getrequest?SN='.self::DEVICE_SN);
        $response->assertOk();
        $this->assertStringContainsString('DATA QUERY tablename=user', $response->getContent());

        $cmdId = (int) ZktecoDeviceCommand::query()
            ->where('device_sn', self::DEVICE_SN)
            ->where('channel', 'getrequest')
            ->value('cmd_id');

        $this->assertGreaterThan(0, $cmdId);

        $body = "user pin=1001\tname=John Doe\tprivilege=0\tcardno=12345\tgroup=1\tdisable=0\n"
            ."user pin=1002\tname=Jane Smith\tprivilege=0\tcardno=\tgroup=1\tdisable=1";

        $importResponse = $this->call(
            'POST',
            '/iclock/querydata?SN='.self::DEVICE_SN.'&cmdid='.$cmdId.'&type=tabledata&tablename=user&count=2',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            $body
        );

        $importResponse->assertOk();

        $this->assertDatabaseHas('zkteco_device_users', [
            'device_sn' => self::DEVICE_SN,
            'pin' => 1001,
            'employee_id' => 1001,
            'name' => 'John Doe',
            'sector_id' => 7,
            'status' => 'active',
            'card_no' => '12345',
            'group_id' => 1,
            'disabled' => false,
            'deleted_at' => null,
        ]);

        $this->assertDatabaseHas('zkteco_device_users', [
            'device_sn' => self::DEVICE_SN,
            'pin' => 1002,
            'employee_id' => 1002,
            'name' => 'Jane Smith',
            'sector_id' => 7,
            'status' => 'inactive',
            'disabled' => true,
            'deleted_at' => null,
        ]);
    }

    public function test_userinfo_cdata_import(): void
    {
        $this->createApprovedDevice(sectorId: 4);

        $body = "PIN=2001\tName=Legacy User\tPrivilege=0\tCard=999";

        $response = $this->call(
            'POST',
            '/iclock/cdata?SN='.self::DEVICE_SN.'&table=USERINFO&count=1',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            $body
        );

        $response->assertOk();
        $response->assertSee('USERINFO=1');

        $this->assertDatabaseHas('zkteco_device_users', [
            'device_sn' => self::DEVICE_SN,
            'pin' => 2001,
            'name' => 'Legacy User',
            'card_no' => '999',
            'deleted_at' => null,
        ]);
    }

    public function test_reimport_preserves_existing_employee_id_mapping(): void
    {
        $this->createApprovedDevice(sectorId: 3);

        ZktecoDeviceUser::query()->create([
            'device_sn' => self::DEVICE_SN,
            'pin' => 100,
            'employee_id' => 999,
            'name' => 'Mapped Employee',
            'sector_id' => 3,
            'status' => 'active',
        ]);

        $body = "user pin=100\tname=Updated Name\tprivilege=0\tcardno=555\tgroup=2\tdisable=0";

        app(ZktecoDeviceUserImportService::class)->upsertFromTabledata(self::DEVICE_SN, $body);

        $this->assertDatabaseHas('zkteco_device_users', [
            'device_sn' => self::DEVICE_SN,
            'pin' => 100,
            'employee_id' => 999,
            'name' => 'Updated Name',
            'card_no' => '555',
            'group_id' => 2,
            'deleted_at' => null,
        ]);
    }

    public function test_local_reconcile_soft_deletes_stale_users_not_on_device(): void
    {
        $this->createApprovedDevice();

        $import = app(ZktecoDeviceUserImportService::class);
        $import->upsertFromTabledata(self::DEVICE_SN, "user pin=1001\tname=Keep One\tprivilege=0\tgroup=1\tdisable=0");
        $import->upsertFromTabledata(self::DEVICE_SN, "user pin=1002\tname=Remove Me\tprivilege=0\tgroup=1\tdisable=0");

        // Reconcile is gated on how much of the mirrored roster the reply would
        // remove, not on the upload's declared count (that is one packet's size).
        $removed = $import->reconcileToPins(self::DEVICE_SN, [
            ['pin' => '1001', 'name' => 'Keep One'],
        ]);

        $this->assertSame(1, $removed);
        $this->assertDatabaseHas('zkteco_device_users', [
            'device_sn' => self::DEVICE_SN,
            'pin' => 1001,
            'deleted_at' => null,
        ]);
        $this->assertSoftDeleted('zkteco_device_users', [
            'device_sn' => self::DEVICE_SN,
            'pin' => 1002,
            'status' => 'deleted',
        ]);
        $this->assertNotNull(
            ZktecoDeviceUser::withTrashed()
                ->where('device_sn', self::DEVICE_SN)
                ->where('pin', 1002)
                ->value('deleted_at')
        );
    }

    public function test_soft_deleted_user_is_restored_when_device_sends_pin_again(): void
    {
        $this->createApprovedDevice();

        $import = app(ZktecoDeviceUserImportService::class);
        $import->upsertFromTabledata(self::DEVICE_SN, "user pin=1002\tname=Remove Me\tprivilege=0\tgroup=1\tdisable=0");
        // The mirror holds only pin 1002, so a one-row reply clears it; the
        // following upsert proves the deleted row is restored, not stuck.
        $import->reconcileToPins(self::DEVICE_SN, [['pin' => '1001']]);

        $import->upsertFromTabledata(self::DEVICE_SN, "user pin=1002\tname=Back Again\tprivilege=0\tgroup=1\tdisable=0");

        $this->assertDatabaseHas('zkteco_device_users', [
            'device_sn' => self::DEVICE_SN,
            'pin' => 1002,
            'name' => 'Back Again',
            'status' => 'active',
            'deleted_at' => null,
        ]);
    }

    public function test_manual_delete_is_not_restored_when_device_still_reports_user(): void
    {
        $this->createApprovedDevice();

        $deviceUser = ZktecoDeviceUser::query()->create([
            'device_sn' => self::DEVICE_SN,
            'sector_id' => 1,
            'employee_id' => 2006,
            'pin' => 2006,
            'name' => 'Khokan Chandra Das',
            'status' => 'active',
        ]);

        app(DeviceCommandQueue::class)->queueUserDeletionAndRemoveFromDatabase($deviceUser);

        app(ZktecoDeviceUserImportService::class)->upsertFromTabledata(
            self::DEVICE_SN,
            "user pin=2006\tname=Khokan Chandra Das\tprivilege=0\tgroup=1\tdisable=0"
        );

        $this->assertSoftDeleted('zkteco_device_users', [
            'device_sn' => self::DEVICE_SN,
            'pin' => 2006,
            'status' => 'deleted',
        ]);
    }

    public function test_dashboard_sync_users_queues_query_for_approved_device(): void
    {
        $this->createApprovedDevice();

        $user = User::factory()->create([
            'is_super_admin' => true,
        ]);

        Livewire::actingAs($user, 'web')
            ->test(ZktecoDashboardPage::class)
            ->set('syncDeviceSn', self::DEVICE_SN)
            ->call('syncUsers')
            ->assertSet('tab', 'users')
            ->assertSet('deviceFilter', self::DEVICE_SN)
            ->assertSet('syncStatusMessage', 'Sync queued — users will appear after the device responds (usually within seconds if online).');

        $this->assertDatabaseHas('zkteco_device_commands', [
            'device_sn' => self::DEVICE_SN,
            'status' => 'pending',
        ]);
    }

    public function test_livewire_sync_status_updates_after_getrequest_delivery(): void
    {
        $this->createApprovedDevice();

        $user = User::factory()->create(['is_super_admin' => true]);

        $component = Livewire::actingAs($user, 'web')
            ->test(ZktecoDashboardPage::class)
            ->set('syncDeviceSn', self::DEVICE_SN)
            ->call('syncUsers');

        $component->assertSee('queued (awaiting getrequest poll)');

        $this->get('/iclock/getrequest?SN='.self::DEVICE_SN)->assertOk();

        $component->call('$refresh')->assertSee('sent (getrequest)');
    }

    public function test_ping_always_returns_ok_without_commands(): void
    {
        app(DeviceCommandQueue::class)->queueUsersQuery(self::DEVICE_SN);

        $response = $this->get('/iclock/ping?SN='.self::DEVICE_SN);
        $response->assertOk();
        $response->assertSee('OK');
        $this->assertStringNotContainsString('DATA QUERY', $response->getContent());

        $this->assertDatabaseHas('zkteco_device_commands', [
            'device_sn' => self::DEVICE_SN,
            'channel' => 'getrequest',
            'status' => 'pending',
        ]);
    }

    public function test_cdata_init_never_contains_command_lines(): void
    {
        app(DeviceCommandQueue::class)->queueUsersQuery(self::DEVICE_SN);

        $response = $this->get('/iclock/cdata?SN='.self::DEVICE_SN.'&options=all&PushOptionsFlag=1&DeviceType=acc');
        $response->assertOk();
        $response->assertSee('registry=ok');
        $this->assertStringNotContainsString('C:', $response->getContent());
        $this->assertStringNotContainsString('DATA QUERY', $response->getContent());
    }

    public function test_cdata_init_includes_push_options_when_flag_set(): void
    {
        $response = $this->get('/iclock/cdata?SN='.self::DEVICE_SN.'&options=all&PushOptionsFlag=1&DeviceType=acc');
        $response->assertOk();
        $response->assertSee('PushOptions=RegDeviceType');
        $this->assertStringNotContainsString('PushOptionsFlag=1', $response->getContent());
    }

    public function test_end_to_end_import_via_cdata_after_getrequest(): void
    {
        $this->createApprovedDevice(sectorId: 7);

        app(DeviceCommandQueue::class)->queueUsersQuery(self::DEVICE_SN);

        $poll = $this->get('/iclock/getrequest?SN='.self::DEVICE_SN);
        $poll->assertOk();
        $this->assertStringContainsString('DATA QUERY tablename=user', $poll->getContent());

        $body = "user pin=1001\tname=Cdata User\tprivilege=0\tcardno=12345\tgroup=1\tdisable=0";

        $importResponse = $this->call(
            'POST',
            '/iclock/cdata?SN='.self::DEVICE_SN.'&table=tabledata&tablename=user&count=1',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            $body
        );

        $importResponse->assertOk();
        $importResponse->assertSee('user=1');

        $this->assertDatabaseHas('zkteco_device_users', [
            'device_sn' => self::DEVICE_SN,
            'pin' => 1001,
            'name' => 'Cdata User',
            'sector_id' => 7,
        ]);
    }

    public function test_cdata_imports_uid_first_user_row_from_senseface(): void
    {
        // Regression (VGU6251500098, 2026-12-09): SenseFace 3A uploads user rows
        // as "user uid=941 cardno= pin=2344 ..." — uid first, not pin first.
        // looksLikeUserTabledata only matched "user pin=", so the row was never
        // imported, tabledata expected storage, the ack was ERROR, and the
        // terminal re-sent the same 141-byte batch every few seconds forever,
        // wedging its upload queue ahead of attendance punches. The parser
        // already splits on uid=; the detector must too.
        $this->createApprovedDevice(sectorId: 7);

        app(DeviceCommandQueue::class)->queueUsersQuery(self::DEVICE_SN);

        $poll = $this->get('/iclock/getrequest?SN='.self::DEVICE_SN);
        $poll->assertOk();
        $this->assertStringContainsString('DATA QUERY tablename=user', $poll->getContent());

        $body = "user uid=941\tcardno=\tpin=2344\tpassword=\tgroup=1\tstarttime=0\tendtime=0\tname=Md Shamim Mia (#2344 - emp-2344)\tprivilege=0\tdisable=0\tverify=0";

        $importResponse = $this->call(
            'POST',
            '/iclock/cdata?SN='.self::DEVICE_SN.'&table=tabledata&tablename=user&count=1',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            $body
        );

        $importResponse->assertOk();
        $importResponse->assertSee('user=1');
        $importResponse->assertDontSee('ERROR');

        $this->assertDatabaseHas('zkteco_device_users', [
            'device_sn' => self::DEVICE_SN,
            'pin' => 2344,
            'name' => 'Md Shamim Mia (#2344 - emp-2344)',
            'sector_id' => 7,
        ]);
    }

    public function test_status_shows_awaiting_getrequest_when_sent_without_poll(): void
    {
        ZktecoDeviceCommand::query()->create([
            'device_sn' => self::DEVICE_SN,
            'channel' => 'getrequest',
            'command_template' => 'C:{CMDID}:'.DeviceCommandQueue::USER_TABLE_QUERY,
            'cmd_id' => 55501,
            'status' => 'sent',
            'sent_at' => now(),
        ]);

        $status = app(DeviceCommandQueue::class)->lastUserQueryStatusForDevice(self::DEVICE_SN);

        $this->assertSame('queued (awaiting getrequest poll)', $status);
    }

    public function test_reopen_fallback_sent_commands_resets_unpolled_rows(): void
    {
        ZktecoDeviceCommand::query()->create([
            'device_sn' => self::DEVICE_SN,
            'channel' => 'getrequest',
            'command_template' => 'C:{CMDID}:'.DeviceCommandQueue::USER_TABLE_QUERY,
            'cmd_id' => 55502,
            'status' => 'sent',
            'sent_at' => now(),
        ]);

        $reopened = app(DeviceCommandQueue::class)->reopenFallbackSentCommands(self::DEVICE_SN);

        $this->assertSame(1, $reopened);
        $this->assertDatabaseHas('zkteco_device_commands', [
            'device_sn' => self::DEVICE_SN,
            'status' => 'pending',
        ]);
    }

    public function test_priority_dequeue_returns_user_query_before_transaction(): void
    {
        ZktecoDeviceCommand::query()->create([
            'device_sn' => self::DEVICE_SN,
            'channel' => 'getrequest',
            'command_template' => 'C:{CMDID}:DATA QUERY tablename=transaction,fielddesc=*,filter=*',
            'status' => 'pending',
        ]);

        ZktecoDeviceCommand::query()->create([
            'device_sn' => self::DEVICE_SN,
            'channel' => 'getrequest',
            'command_template' => 'C:{CMDID}:'.DeviceCommandQueue::USER_TABLE_QUERY,
            'status' => 'pending',
        ]);

        $response = $this->get('/iclock/getrequest?SN='.self::DEVICE_SN);
        $response->assertOk();

        $content = $response->getContent();
        $this->assertStringContainsString('DATA QUERY tablename=user', $content);
        $this->assertLessThan(
            strpos($content, 'transaction') ?: PHP_INT_MAX,
            strpos($content, 'tablename=user') ?: PHP_INT_MAX
        );
    }

    public function test_sync_queues_under_canonical_device_sn(): void
    {
        AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_sn' => 'CANONICAL-SN-001',
            'device_identifier' => 'DISPLAY-ID-001',
            'device_name' => 'Alias Device',
            'sector_id' => 1,
            'status' => 'approved',
        ]);

        $user = User::factory()->create(['is_super_admin' => true]);

        Livewire::actingAs($user, 'web')
            ->test(ZktecoDashboardPage::class)
            ->set('syncDeviceSn', 'DISPLAY-ID-001')
            ->call('syncUsers');

        $this->assertDatabaseHas('zkteco_device_commands', [
            'device_sn' => 'CANONICAL-SN-001',
            'status' => 'pending',
        ]);

        $this->assertDatabaseMissing('zkteco_device_commands', [
            'device_sn' => 'DISPLAY-ID-001',
        ]);
    }

    public function test_transaction_auto_queue_skipped_during_active_user_sync(): void
    {
        app(DeviceCommandQueue::class)->queueUsersQuery(self::DEVICE_SN);

        $this->get('/iclock/getrequest?SN='.self::DEVICE_SN)->assertOk();

        $this->assertDatabaseMissing('zkteco_device_commands', [
            'device_sn' => self::DEVICE_SN,
            'status' => 'pending',
            'command_template' => 'C:{CMDID}:DATA QUERY tablename=transaction,fielddesc=*,filter=*',
        ]);
    }

    public function test_queue_user_registration_persists_sector_id(): void
    {
        $this->createApprovedDevice(sectorId: 12);

        app(DeviceCommandQueue::class)->queueUserRegistration([
            'device_sn' => self::DEVICE_SN,
            'sector_id' => 12,
            'employeeId' => 55,
            'pin' => 55,
            'name' => 'Sector User',
        ]);

        $this->assertDatabaseHas('zkteco_device_users', [
            'device_sn' => self::DEVICE_SN,
            'pin' => 55,
            'sector_id' => 12,
        ]);
    }

    public function test_repeated_user_writes_for_one_pin_collapse_to_one_pending_row(): void
    {
        $this->createApprovedDevice();

        foreach (['Abu Hanif', 'Abu Hanif (#55 · 55)', 'Abu Hanif (#55 · emp-055)'] as $name) {
            app(DeviceCommandQueue::class)->queueUserRegistration([
                'device_sn' => self::DEVICE_SN,
                'sector_id' => 1,
                'employeeId' => 55,
                'pin' => 55,
                'name' => $name,
            ]);
        }

        $pending = ZktecoDeviceCommand::query()
            ->where('device_sn', self::DEVICE_SN)
            ->where('pin', 55)
            ->where('status', 'pending')
            ->where('command_template', 'like', '%DATA UPDATE user%')
            ->get();

        // One row per delivery channel (getrequest + service_control) — not one
        // per run. Three registrations used to leave six. Legacy names are
        // migrated to the simple "(55)" form on the way through.
        $this->assertCount(2, $pending, 'A rename sweep must leave one pending write per channel, not one per run.');
        foreach ($pending as $row) {
            $this->assertStringContainsString('Name=Abu Hanif (55)', (string) $row->command_template);
        }
    }

    public function test_a_stale_user_write_expires_instead_of_staying_pending(): void
    {
        $this->createApprovedDevice();

        app(DeviceCommandQueue::class)->queueUserRegistration([
            'device_sn' => self::DEVICE_SN,
            'sector_id' => 1,
            'employeeId' => 56,
            'pin' => 56,
            'name' => 'Stale User',
        ]);

        ZktecoDeviceCommand::query()
            ->where('device_sn', self::DEVICE_SN)
            ->where('pin', 56)
            ->where('status', 'pending')
            ->update(['created_at' => now()->subHours(3)]);

        $expired = app(DeviceCommandQueue::class)->expireStaleUserSyncCommands(self::DEVICE_SN, 60);

        $this->assertGreaterThan(0, $expired);
        $this->assertSame(0, ZktecoDeviceCommand::query()
            ->where('device_sn', self::DEVICE_SN)
            ->where('pin', 56)
            ->where('status', 'pending')
            ->count());
    }

    private function createApprovedDevice(int $sectorId = 1): AttendanceDevice
    {
        return AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_sn' => self::DEVICE_SN,
            'device_identifier' => self::DEVICE_SN,
            'device_name' => 'Sync Test Device',
            'sector_id' => $sectorId,
            'status' => 'approved',
        ]);
    }

    public function test_device_name_is_ascii_and_within_the_firmware_budget(): void
    {
        $safe = DeviceSafeName::forZkteco('Abdul Karim (233)');
        $budget = (int) config('zkteco.device_name_max_bytes');

        $this->assertSame('Abdul Karim (233)', $safe);
        $this->assertSame(1, preg_match('/^[\x20-\x7E]+$/', $safe), 'Name must survive a firmware ASCII buffer');
        $this->assertLessThanOrEqual($budget, strlen($safe));
    }

    public function test_device_name_keeps_the_number_when_the_human_name_is_too_long(): void
    {
        $safe = DeviceSafeName::forZkteco('A Very Long Bangladeshi Employee Name Here Indeed (5678)');
        $budget = (int) config('zkteco.device_name_max_bytes');

        $this->assertLessThanOrEqual($budget, strlen($safe));
        $this->assertStringEndsWith('(5678)', $safe, 'The employee number must reach the terminal');
    }

    public function test_the_budget_is_large_enough_for_a_real_long_name(): void
    {
        // The production terminal held a 37-byte legacy name, proving its buffer
        // is at least that large; a name like this must therefore survive whole.
        $name = 'Md Nazrul Islam Liton (100)';

        $this->assertGreaterThanOrEqual(strlen($name), (int) config('zkteco.device_name_max_bytes'));
        $this->assertSame($name, DeviceSafeName::forZkteco($name));
    }

    public function test_device_name_transliterates_instead_of_dropping_characters(): void
    {
        $safe = DeviceSafeName::forZkteco('José García (77)');

        $this->assertSame('Jose Garcia (77)', $safe);
        $this->assertSame(1, preg_match('/^[\x20-\x7E]+$/', $safe));
    }

    public function test_registration_stores_the_same_name_it_sends_to_the_terminal(): void
    {
        $queue = app(DeviceCommandQueue::class);

        $user = $queue->queueUserRegistration([
            'device_sn' => self::DEVICE_SN,
            'pin' => 94,
            'employeeId' => 94,
            'name' => 'Abu Hanif (193)',
        ]);

        $this->assertSame('Abu Hanif (193)', $user->name);

        $sent = ZktecoDeviceCommand::query()
            ->where('device_sn', self::DEVICE_SN)
            ->where('pin', 94)
            ->where('command_template', 'like', '%DATA UPDATE user%')
            ->value('command_template');

        $this->assertNotNull($sent);
        $this->assertStringContainsString('Name=Abu Hanif (193)', (string) $sent);
        $this->assertDoesNotMatchRegularExpression('/Name=[^\t]*[^\x20-\x7E\t]/', (string) $sent);
    }

    public function test_legacy_roster_names_are_migrated_to_the_simple_format(): void
    {
        $this->assertSame('Abu Hanif (193)', DeviceSafeName::forZkteco('Abu Hanif (#94 · emp-193)'));
        $this->assertSame('Abu Hanif (94)', DeviceSafeName::forZkteco('Abu Hanif (#94)'));
    }

    public function test_historical_name_writes_do_not_block_a_new_rename(): void
    {
        $device = $this->createApprovedDevice();
        ErpEmployee::query()->create([
            'erp_employee_id' => 94,
            'name' => 'Abu Hanif',
            'emp_id' => 'emp-193',
            'pin' => 94,
            'employment_status' => ErpEmployee::STATUS_APPROVED,
        ]);

        // The terminal still reports yesterday's name, so a rename is needed.
        ZktecoDeviceUser::query()->create([
            'device_sn' => self::DEVICE_SN,
            'employee_id' => 94,
            'pin' => 94,
            'name' => 'Abu Hanif (#94 · emp-193)',
            'status' => 'active',
        ]);

        // A long history of writes carrying the OLD name. These are not attempts
        // at the rename, so they must not disable it.
        for ($i = 0; $i < 10; $i++) {
            ZktecoDeviceCommand::query()->create([
                'device_sn' => self::DEVICE_SN,
                'pin' => 94,
                'channel' => 'getrequest',
                'command_template' => "C:{CMDID}:DATA UPDATE user\tPin=94\tName=Abu Hanif (#94 · emp-193)\tPrivilege=0",
                'status' => 'failed',
            ]);
        }

        $queued = app(DeviceUserSyncService::class)->syncEmployees([94], [$device->id]);

        $this->assertSame(1, $queued['queued'], 'Historical writes must not block the new rename.');

        $this->assertDatabaseHas('zkteco_device_users', [
            'device_sn' => self::DEVICE_SN,
            'pin' => 94,
            'name' => 'Abu Hanif (193)',
        ]);
    }

    public function test_a_rename_stops_being_requeued_after_the_attempt_cap(): void
    {
        $device = $this->createApprovedDevice();
        ErpEmployee::query()->create([
            'erp_employee_id' => 94,
            'name' => 'Abu Hanif',
            'emp_id' => 'emp-193',
            'pin' => 94,
            'employment_status' => ErpEmployee::STATUS_APPROVED,
        ]);

        // The terminal keeps reporting an older name, so a rename looks needed.
        ZktecoDeviceUser::query()->create([
            'device_sn' => self::DEVICE_SN,
            'employee_id' => 94,
            'pin' => 94,
            'name' => 'Abu Hanif',
            'status' => 'active',
        ]);

        $cap = (int) config('zkteco.rename_requeue_max_attempts', 3);

        // This time the writes already carry the name being pushed, so the cap
        // applies and the loop stops.
        for ($i = 0; $i < $cap; $i++) {
            ZktecoDeviceCommand::query()->create([
                'device_sn' => self::DEVICE_SN,
                'pin' => 94,
                'channel' => 'getrequest',
                'command_template' => "C:{CMDID}:DATA UPDATE user\tPin=94\tName=Abu Hanif (193)\tPrivilege=0",
                'status' => 'failed',
            ]);
        }

        $queued = app(DeviceUserSyncService::class)->syncEmployees([94], [$device->id]);

        $this->assertSame(0, $queued['queued'], 'Rename must stop looping once the attempt cap is reached');
        $this->assertSame('Abu Hanif', ZktecoDeviceUser::query()->where('pin', 94)->value('name'));
    }

    public function test_registration_records_the_sent_name_separately_from_the_device_name(): void
    {
        app(DeviceCommandQueue::class)->queueUserRegistration([
            'device_sn' => self::DEVICE_SN,
            'pin' => 94,
            'employeeId' => 94,
            'name' => 'Abu Hanif (193)',
        ]);

        $user = ZktecoDeviceUser::query()->where('pin', 94)->firstOrFail();

        $this->assertSame('Abu Hanif (193)', $user->sent_name);
        $this->assertNull($user->name_confirmed_at);
    }

    public function test_a_roster_import_keeps_the_device_name_and_flags_a_mismatch(): void
    {
        app(DeviceCommandQueue::class)->queueUserRegistration([
            'device_sn' => self::DEVICE_SN,
            'pin' => 94,
            'employeeId' => 94,
            'name' => 'Abu Hanif (193)',
        ]);

        // The terminal reports an older name: it never took the rename.
        app(ZktecoDeviceUserImportService::class)->upsertFromTabledata(
            self::DEVICE_SN,
            "PIN=94\tName=Abu Hanif (#94 · emp-193)\tPrivilege=0\tCardNo=\tGroup=1\tDisable=0\n"
        );

        $user = ZktecoDeviceUser::query()->where('pin', 94)->firstOrFail();

        $this->assertSame('Abu Hanif (#94 · emp-193)', $user->name, 'The device is the authority on what it stores.');
        $this->assertSame('Abu Hanif (193)', $user->sent_name, 'What we asked for is preserved.');
        $this->assertFalse($user->nameApplied(), 'A differing report must be visible as not applied.');
        $this->assertNull($user->name_confirmed_at);
    }

    public function test_a_matching_report_confirms_the_name(): void
    {
        app(DeviceCommandQueue::class)->queueUserRegistration([
            'device_sn' => self::DEVICE_SN,
            'pin' => 94,
            'employeeId' => 94,
            'name' => 'Abu Hanif (193)',
        ]);

        app(ZktecoDeviceUserImportService::class)->upsertFromTabledata(
            self::DEVICE_SN,
            "PIN=94\tName=Abu Hanif (193)\tPrivilege=0\tCardNo=\tGroup=1\tDisable=0\n"
        );

        $user = ZktecoDeviceUser::query()->where('pin', 94)->firstOrFail();

        $this->assertTrue($user->nameApplied());
        $this->assertNotNull($user->name_confirmed_at);
    }
}
