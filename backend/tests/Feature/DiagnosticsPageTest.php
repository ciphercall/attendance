<?php

namespace Tests\Feature;

use App\Livewire\Admin\DiagnosticsPage;
use App\Models\AttendanceDevice;
use App\Models\ErpEmployee;
use App\Models\User;
use App\Models\ZktecoAccessEvent;
use App\Models\ZktecoDeviceCommand;
use App\Models\ZktecoRawLog;
use App\Services\Diagnostics\LogTailReader;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The page exists because an incident cannot need shell access to diagnose.
 * These pin that it renders for an admin, refuses someone without the
 * permission, and that each panel says the true thing rather than a blank.
 */
class DiagnosticsPageTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_SN = 'VGU6251500098';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_a_super_admin_can_open_the_page(): void
    {
        $this->device();

        $this->page()
            ->assertOk()
            ->assertSee('Diagnostics')
            ->assertSee('Delivery')
            ->assertSee('Ingestion')
            ->assertSee('Application log');
    }

    public function test_page_renders_when_attendance_devices_table_has_no_last_seen_at_column(): void
    {
        // Regression: devices() selected last_seen_at from new_attendance_devices,
        // a column that table never had (only hikvision_devices does). In
        // production that 500'd the whole diagnostics page.
        $this->device();

        ZktecoRawLog::query()->create([
            'device_sn' => self::DEVICE_SN,
            'endpoint' => '/iclock/getrequest',
            'method' => 'GET',
        ]);

        $this->page()
            ->assertOk()
            ->assertSee(self::DEVICE_SN)
            ->assertSee('Delivery');
    }

    public function test_page_renders_for_a_device_that_has_never_sent_anything(): void
    {
        // The production row shape that 500'd: a registered device with no raw
        // logs at all. devices() derives last-seen from zkteco_raw_logs, so a
        // missing row must render as "never seen", not throw.
        $this->device();

        $this->page()
            ->assertOk()
            ->assertSee(self::DEVICE_SN)
            ->assertSee('Delivery');
    }

    public function test_a_repeating_upload_shows_its_table_and_ack(): void
    {
        // The screenshot must answer "what did we send back" without a shell: a
        // deterministic body answered with ERROR is a resend loop.
        $this->device();

        foreach (range(1, 3) as $i) {
            ZktecoRawLog::query()->create([
                'device_sn' => self::DEVICE_SN,
                'endpoint' => '/iclock/cdata',
                'method' => 'POST',
                'query_params' => ['SN' => self::DEVICE_SN, 'table' => 'tabledata', 'tablename' => 'userpic'],
                'raw_body' => str_repeat('x', 120),
                'response_status' => 200,
                'response_preview' => 'ERROR',
            ]);
        }

        $this->page()
            ->assertOk()
            ->assertSee('table=tabledata')
            ->assertSee('ack: ERROR')
            ->assertSee('repeating');
    }

    public function test_the_command_outbox_is_visible(): void
    {
        $this->device();

        ZktecoDeviceCommand::query()->create([
            'device_sn' => self::DEVICE_SN,
            'channel' => 'getrequest',
            'command_template' => 'C:{CMDID}:DATA QUERY tablename=transaction,fielddesc=*,filter=*',
            'status' => 'sent',
            'sent_at' => now(),
        ]);

        $this->page()
            ->assertOk()
            ->assertSee('Command outbox')
            ->assertSee('transaction query')
            ->assertSee('sent: 1');
    }

    public function test_a_user_without_the_permission_is_refused(): void
    {
        $user = User::factory()->create(['is_super_admin' => false, 'is_admin' => false]);
        $this->actingAs($user);

        Livewire::test(DiagnosticsPage::class)->assertForbidden();
    }

    public function test_the_delivery_panel_names_a_terminal_that_never_arrives(): void
    {
        $this->device();

        // No raw logs at all — the case that used to be indistinguishable from
        // "arrived but produced nothing".
        $this->page()
            ->assertOk()
            ->assertSee('is not reaching the app in this window')
            ->assertSee('attendance.ciphercall.dev');
    }

    public function test_an_upload_with_no_rows_is_reported_as_such(): void
    {
        $this->device();

        ZktecoRawLog::query()->create([
            'device_sn' => self::DEVICE_SN,
            'endpoint' => '/iclock/cdata',
            'method' => 'POST',
            'raw_body' => "PIN=1\tName=Test\t",
            'processed_at' => null,
        ]);

        $this->page()
            ->assertOk()
            ->assertSee('no rows')
            ->assertSee('PIN=1');
    }

    public function test_a_processed_upload_is_not_reported_as_unprocessed(): void
    {
        $this->device();

        ZktecoRawLog::query()->create([
            'device_sn' => self::DEVICE_SN,
            'endpoint' => '/iclock/cdata',
            'method' => 'POST',
            'raw_body' => "PIN=1\t",
            'processed_at' => now(),
        ]);

        $this->page()->assertOk()->assertSee('processed');
    }

    public function test_only_polling_is_called_out(): void
    {
        $this->device();

        ZktecoRawLog::query()->create([
            'device_sn' => self::DEVICE_SN,
            'endpoint' => '/iclock/getrequest',
            'method' => 'GET',
        ]);

        $this->page()
            ->assertOk()
            ->assertSee('Only command polling')
            // The sentence wraps in the Blade template, so assert on a phrase
            // that cannot be split across lines.
            ->assertSee('/iclock/getrequest')
            ->assertSee('usual cause');
    }

    public function test_a_punch_ahead_of_the_server_clock_is_counted_separately(): void
    {
        $this->device();
        $this->employee(1);

        $this->event(1, now()->addHours(6));

        $this->page()
            ->assertOk()
            ->assertSee('Punch stamped ahead of server')
            ->assertSee('isUnusableMachinePunchTime');
    }

    public function test_pins_with_no_employee_are_counted(): void
    {
        $this->device();
        $this->employee(1);

        $this->event(424242, now()->subMinutes(5));

        $this->page()
            ->assertOk()
            ->assertSee('PINs with no ERP employee')
            ->assertSee('424242');
    }

    public function test_the_log_tail_reads_a_bounded_window(): void
    {
        $path = storage_path('logs/laravel.log');
        $existed = is_file($path);
        $previous = $existed ? (string) file_get_contents($path) : null;

        try {
            // 2 MB: far bigger than the 512 KB window this reader is allowed to
            // touch, so a passing test also proves it does not read it all.
            $filler = str_repeat("OLD LINE\n", 210000);
            file_put_contents($path, $filler."THE LAST LINE\n");

            $reader = app(LogTailReader::class);
            $lines = $reader->tail('laravel.log');

            $this->assertLessThanOrEqual(60000, count($lines));
            $this->assertSame('THE LAST LINE', end($lines));
        } finally {
            if ($existed && $previous !== null) {
                file_put_contents($path, $previous);
            } else {
                @unlink($path);
            }
        }
    }

    protected function tearDown(): void
    {
        // The log test must not leak a 2 MB fixture into other tests.
        $path = storage_path('logs/laravel.log');
        if (is_file($path) && filesize($path) > 4 * 1024 * 1024) {
            @unlink($path);
        }

        parent::tearDown();
    }

    private function page(): Testable
    {
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'is_admin' => true]));

        return Livewire::test(DiagnosticsPage::class);
    }

    private function device(): AttendanceDevice
    {
        return AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_sn' => self::DEVICE_SN,
            'device_identifier' => self::DEVICE_SN,
            'device_name' => 'Gate Terminal',
            'status' => 'approved',
            'model' => 'F18',
        ]);
    }

    private function event(int $pin, Carbon $at): ZktecoAccessEvent
    {
        return ZktecoAccessEvent::query()->create([
            'event_hash' => hash('sha256', $pin.'|'.$at->toIso8601String()),
            'device_sn' => self::DEVICE_SN,
            'pin' => $pin,
            'event_time' => $at,
            'event_label' => 'Access Granted',
            'event_category' => 'access',
        ]);
    }

    private function employee(int $id): ErpEmployee
    {
        return ErpEmployee::query()->create([
            'erp_employee_id' => $id,
            'emp_id' => 'emp-'.$id,
            'pin' => (string) $id,
            'name' => 'Abdul Karim',
            'employment_status' => ErpEmployee::STATUS_APPROVED,
            'sector_id' => 1,
        ]);
    }
}
