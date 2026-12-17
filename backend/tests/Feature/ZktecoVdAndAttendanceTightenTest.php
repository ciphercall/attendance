<?php

namespace Tests\Feature;

use App\Models\AttendanceRequest;
use App\Models\User;
use App\Models\ZktecoAccessEvent;
use App\Services\AttendanceRequestWorkflowService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ZktecoVdAndAttendanceTightenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Dhaka']);
        Cache::flush();
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_guest_get_to_vd_redirects_to_login(): void
    {
        $this->get('/zkteco-vd.php')->assertRedirect('/login');
    }

    public function test_user_without_maintenance_permission_cannot_open_vd(): void
    {
        $user = User::factory()->create();
        $role = Role::query()->create(['name' => 'Dashboard Viewer Only Vd', 'guard_name' => 'web']);
        $role->givePermissionTo('zkteco.dashboard.view');
        $user->assignRole($role);

        $this->actingAs($user)
            ->get('/zkteco-vd.php')
            ->assertForbidden();
    }

    public function test_super_admin_post_starts_vd_spawn_helper(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole(Role::findByName('Super Admin', 'web'));

        $called = false;
        $this->app->instance('zkteco.vd.spawn', function () use (&$called) {
            $called = true;

            return true;
        });

        $this->actingAs($user)
            ->from('/zkteco-vd.php')
            ->post('/zkteco-vd.php', [
                'reclaim_acknowledged' => '1',
            ])
            ->assertRedirect('/zkteco-vd.php')
            ->assertSessionHas('status');

        $this->assertTrue($called);
    }

    public function test_reclaim_command_pretend_succeeds_on_sqlite(): void
    {
        $exit = Artisan::call('zkteco:reclaim-raw-log-disk', ['--pretend' => true]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Pretend only', Artisan::output());
    }

    public function test_reclaim_command_refuses_without_force(): void
    {
        $this->assertSame(1, Artisan::call('zkteco:reclaim-raw-log-disk'));
        $this->assertSame(1, Artisan::call('zkteco:restore-shifted-event-times'));
    }

    public function test_exit_only_without_in_does_not_insert_row(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 18:00:00', 'Asia/Dhaka'));

        $event = ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'exit-only-no-in'),
            'device_sn' => 'TEST-SN-VD',
            'employee_id' => 6010,
            'pin' => 6010,
            'event_time' => Carbon::parse('2026-08-10 17:00:00', 'Asia/Dhaka'),
            'event_code' => 0,
            'event_label' => 'Normal Punch Open',
            'event_category' => 'access',
            'in_out_status' => 1,
            'in_out_label' => 'Check-Out',
            'source' => 'rtlog',
            'payload' => '{}',
            'recorded_at' => Carbon::parse('2026-08-10 17:01:00', 'Asia/Dhaka'),
        ]);

        app(AttendanceRequestWorkflowService::class)->recordFromAccessEvent($event);

        $this->assertSame(0, AttendanceRequest::query()->where('employee_id', 6010)->count());

        Carbon::setTestNow();
    }

    public function test_querydata_does_not_extend_out_when_in_exists(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 18:00:00', 'Asia/Dhaka'));

        AttendanceRequest::query()->create([
            'employee_id' => 6011,
            'device_type' => 'zkteco',
            'device_identifier' => 'TEST-SN-VD',
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-10',
            'requested_in_time' => '2026-08-10 08:00:00',
            'requested_out_time' => null,
            'status' => 'pending',
        ]);

        $dump = ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'querydata-no-extend-out'),
            'device_sn' => 'TEST-SN-VD',
            'employee_id' => 6011,
            'pin' => 6011,
            'event_time' => Carbon::parse('2026-08-10 12:00:00', 'Asia/Dhaka'),
            'event_code' => 0,
            'event_label' => 'Normal Punch Open',
            'event_category' => 'access',
            'in_out_status' => 2,
            'in_out_label' => 'N/A',
            'source' => 'querydata',
            'payload' => '{}',
            'recorded_at' => Carbon::parse('2026-08-10 12:01:00', 'Asia/Dhaka'),
        ]);

        app(AttendanceRequestWorkflowService::class)->recordFromAccessEvent($dump);

        $row = AttendanceRequest::query()->where('employee_id', 6011)->first();
        $this->assertNotNull($row);
        $this->assertSame('2026-08-10 08:00:00', $row->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertNull($row->requested_out_time);

        Carbon::setTestNow();
    }

    public function test_rtlog_still_extends_out_on_later_punch(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 18:00:00', 'Asia/Dhaka'));

        AttendanceRequest::query()->create([
            'employee_id' => 6012,
            'device_type' => 'zkteco',
            'device_identifier' => 'TEST-SN-VD',
            'request_type' => 'zkteco_daily_span',
            'workflow_stage' => 'Requested',
            'request_date' => '2026-08-10',
            'requested_in_time' => '2026-08-10 08:00:00',
            'requested_out_time' => null,
            'status' => 'pending',
        ]);

        $later = ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'rtlog-extends-out'),
            'device_sn' => 'TEST-SN-VD',
            'employee_id' => 6012,
            'pin' => 6012,
            'event_time' => Carbon::parse('2026-08-10 17:00:00', 'Asia/Dhaka'),
            'event_code' => 0,
            'event_label' => 'Normal Punch Open',
            'event_category' => 'access',
            'in_out_status' => 2,
            'in_out_label' => 'N/A',
            'source' => 'rtlog',
            'payload' => '{}',
            'recorded_at' => Carbon::parse('2026-08-10 17:01:00', 'Asia/Dhaka'),
        ]);

        app(AttendanceRequestWorkflowService::class)->recordFromAccessEvent($later);

        $row = AttendanceRequest::query()->where('employee_id', 6012)->first();
        $this->assertSame('2026-08-10 17:00:00', $row?->requested_out_time?->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }

    public function test_restore_shifted_event_times_only_undoes_past_shifts(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 18:00:00', 'Asia/Dhaka'));

        $pastShift = ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'restore-past-shift'),
            'device_sn' => 'TEST-SN-VD',
            'employee_id' => 6013,
            'pin' => 6013,
            'event_time' => Carbon::parse('2026-08-08 09:00:00', 'Asia/Dhaka'),
            'event_code' => 0,
            'event_label' => 'Normal Punch Open',
            'event_category' => 'access',
            'in_out_status' => 0,
            'in_out_label' => 'Check-In',
            'source' => 'rtlog',
            'payload' => ['device_time_raw' => '2026-08-09 09:00:00'],
            'recorded_at' => Carbon::parse('2026-08-10 00:13:00', 'Asia/Dhaka'),
        ]);

        $aheadClamp = ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', 'restore-ahead-clamp'),
            'device_sn' => 'TEST-SN-VD',
            'employee_id' => 6014,
            'pin' => 6014,
            'event_time' => Carbon::parse('2026-08-10 09:00:00', 'Asia/Dhaka'),
            'event_code' => 0,
            'event_label' => 'Normal Punch Open',
            'event_category' => 'access',
            'in_out_status' => 0,
            'in_out_label' => 'Check-In',
            'source' => 'rtlog',
            'payload' => ['device_time_raw' => '2026-08-11 09:00:00'],
            'recorded_at' => Carbon::parse('2026-08-10 00:13:00', 'Asia/Dhaka'),
        ]);

        $this->assertSame(0, Artisan::call('zkteco:restore-shifted-event-times', [
            '--force' => true,
            '--days' => 14,
        ]));

        $pastShift->refresh();
        $aheadClamp->refresh();
        $this->assertSame('2026-08-09 09:00:00', Carbon::parse($pastShift->event_time)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-10 09:00:00', Carbon::parse($aheadClamp->event_time)->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }
}
