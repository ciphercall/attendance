<?php

namespace Tests\Feature;

use App\Livewire\Devices\DeviceUserSyncPage;
use App\Models\AttendanceDevice;
use App\Models\ErpEmployee;
use App\Models\User;
use App\Models\ZktecoDeviceCommand;
use App\Models\ZktecoDeviceUser;
use App\Services\Devices\DeviceUserSyncService;
use App\Services\Devices\DeviceUserSyncStatusService;
use App\Services\ZKTeco\ZktecoDeviceUserImportService;
use App\Support\Devices\DeviceSafeName;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The roster mirror can only legitimately shrink when a reply is plausible.
 *
 * These pin the guard that tells a truncated reply from a terminal that
 * genuinely lost users. The failure mode is silent: a short reply used to
 * soft-delete every live user it omitted.
 */
class ZktecoRosterDriftTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_SN = 'VGU6251500098';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);

        config([
            'devices.sync.enabled' => true,
            'zkteco.dashboard.auto_queue_user_queries' => false,
            'zkteco.command_poll_fallback_enabled' => false,
        ]);
    }

    public function test_a_short_reply_does_not_soft_delete_the_users_it_omits(): void
    {
        $device = $this->device();
        $this->seedRoster($device, range(1, 617));

        // 128 rows against a 617-row mirror is one paginated packet, not a
        // terminal that lost 489 users.
        $removed = $this->importer()->reconcileToPins(self::DEVICE_SN, $this->rows(range(1, 128)));

        $this->assertSame(0, $removed);
        $this->assertSame(617, $this->activeRosterCount());
    }

    public function test_a_plausible_reply_still_reconciles(): void
    {
        $device = $this->device();
        $this->seedRoster($device, range(1, 100));

        // 85 of 100 = 85%, the same share the legitimate ERP sweep cleared.
        $removed = $this->importer()->reconcileToPins(self::DEVICE_SN, $this->rows(range(1, 85)));

        $this->assertSame(15, $removed);
        $this->assertSame(85, $this->activeRosterCount());
    }

    public function test_an_empty_reply_never_reconciles(): void
    {
        $device = $this->device();
        $this->seedRoster($device, [1, 2, 3]);

        $removed = $this->importer()->reconcileToPins(self::DEVICE_SN, []);

        $this->assertSame(0, $removed);
        $this->assertSame(3, $this->activeRosterCount());
    }

    public function test_an_empty_mirror_accepts_any_reply(): void
    {
        $device = $this->device();

        $removed = $this->importer()->reconcileToPins(self::DEVICE_SN, $this->rows([1, 2]));

        $this->assertSame(0, $removed);
    }

    public function test_the_high_water_mark_rises_and_never_falls(): void
    {
        $device = $this->device();

        $this->importer()->recordObservedRosterSize(self::DEVICE_SN, 1283);
        $this->assertSame(1283, $device->refresh()->observed_user_high_water);

        // A smaller reply is one page, not evidence the roster shrank.
        $this->importer()->recordObservedRosterSize(self::DEVICE_SN, 128);
        $this->assertSame(1283, $device->refresh()->observed_user_high_water);

        $this->importer()->recordObservedRosterSize(self::DEVICE_SN, 1500);
        $this->assertSame(1500, $device->refresh()->observed_user_high_water);
        $this->assertNotNull($device->refresh()->observed_user_high_water_at);
    }

    public function test_roster_observation_reports_no_delta_at_all(): void
    {
        $device = $this->device();
        $this->seedRoster($device, [1, 2, 3]);
        $this->importer()->recordObservedRosterSize(self::DEVICE_SN, 10);

        $observation = app(DeviceUserSyncStatusService::class)->rosterObservation($device->refresh());

        $this->assertSame(3, $observation['mirror']);
        $this->assertSame(10, $observation['high_water']);
        // Comparing against a lower bound is what produced "-489 on device".
        $this->assertArrayNotHasKey('delta', $observation);
        $this->assertArrayNotHasKey('reported', $observation);
    }

    public function test_roster_observation_stays_unknown_until_observed(): void
    {
        $device = $this->device();
        $this->seedRoster($device, [1, 2]);

        $observation = app(DeviceUserSyncStatusService::class)->rosterObservation($device->refresh());

        $this->assertSame(2, $observation['mirror']);
        $this->assertNull($observation['high_water']);
        $this->assertNull($observation['at']);
    }

    public function test_the_page_shows_the_high_water_mark_not_a_delta(): void
    {
        $this->appUser();
        $device = $this->device();
        $this->seedRoster($device, [1, 2, 3]);
        $this->importer()->recordObservedRosterSize(self::DEVICE_SN, 9);

        Livewire::test(DeviceUserSyncPage::class)
            ->assertOk()
            ->assertSee('3 in app')
            ->assertSee('highest seen 9')
            // The old bug rendered "<n> on device (-489)" with a computed delta.
            ->assertDontSee('on device (')
            ->assertDontSee('count not reported yet')
            ->assertDontSee('+6');
    }

    public function test_the_page_says_unobserved_rather_than_zero(): void
    {
        $this->appUser();
        $device = $this->device();
        $this->seedRoster($device, [1]);

        Livewire::test(DeviceUserSyncPage::class)
            ->assertOk()
            ->assertSee('roster not observed yet')
            ->assertDontSee('0 on device');
    }

    public function test_rebuilding_the_roster_queues_a_query_and_no_delete(): void
    {
        $device = $this->device();

        $result = app(DeviceUserSyncService::class)->rebuildRoster([(int) $device->id]);

        $this->assertSame(1, $result['queued']);
        $this->assertSame(0, $result['failed']);

        $templates = ZktecoDeviceCommand::query()
            ->where('device_sn', self::DEVICE_SN)
            ->pluck('command_template')
            ->all();

        $this->assertNotEmpty($templates);
        foreach ($templates as $template) {
            $this->assertStringNotContainsString('DATA DELETE', $template);
            $this->assertStringNotContainsString('DELETE USER', $template);
        }
    }

    public function test_a_legacy_name_is_requeued_even_past_the_attempt_cap(): void
    {
        $device = $this->device();
        $employee = ErpEmployee::query()->create([
            'erp_employee_id' => 12,
            'emp_id' => 'emp-111',
            'pin' => '12',
            'name' => 'Md Yousuf Ahmed',
            'sector_id' => 1,
        ]);

        ZktecoDeviceUser::query()->create([
            'device_sn' => self::DEVICE_SN,
            'pin' => 12,
            'employee_id' => 12,
            'name' => 'Md Yousuf Ahmed (#12 · emp-111)',
            'status' => 'active',
        ]);

        // Three earlier attempts at the target name would trip the automatic cap.
        foreach (range(1, 3) as $attempt) {
            ZktecoDeviceCommand::query()->create([
                'device_sn' => self::DEVICE_SN,
                'channel' => 'getrequest',
                'pin' => 12,
                'command_template' => "C:{CMDID}:DATA UPDATE user\tPin=12\tName=".$employee->deviceDisplayName()."\t",
                'cmd_id' => 9000 + $attempt,
                'status' => 'acked',
            ]);
        }

        $result = app(DeviceUserSyncService::class)->requeueLegacyNames([(int) $device->id]);

        $this->assertSame(1, $result['queued']);
        $this->assertDatabaseHas('zkteco_device_users', [
            'device_sn' => self::DEVICE_SN,
            'pin' => 12,
            'sent_name' => DeviceSafeName::forZkteco('Md Yousuf Ahmed (111)'),
        ]);
    }

    public function test_a_current_format_name_is_left_alone_by_the_repush(): void
    {
        $device = $this->device();
        $this->seedRosterWithName(1, 'Abdul Karim (233)');

        $result = app(DeviceUserSyncService::class)->requeueLegacyNames([(int) $device->id]);

        $this->assertSame(0, $result['queued']);
        $this->assertSame(1, $result['skipped']);
    }

    public function test_the_legacy_detector_matches_both_old_shapes_only(): void
    {
        $this->assertTrue(DeviceSafeName::isLegacyFormat('Abu Hanif (#94 · emp-193)'));
        $this->assertTrue(DeviceSafeName::isLegacyFormat('Abu Hanif (#94)'));
        $this->assertFalse(DeviceSafeName::isLegacyFormat('Abdul Karim (233)'));
        $this->assertFalse(DeviceSafeName::isLegacyFormat('Md Nazrul Islam Liton'));
    }

    public function test_the_name_budget_fallback_matches_the_configured_default(): void
    {
        // The two disagreed once (24 vs 40) and the short one silently won at
        // every call site that resolved config lazily.
        $this->assertSame(40, (int) config('zkteco.device_name_max_bytes'));
    }

    private function importer(): ZktecoDeviceUserImportService
    {
        return app(ZktecoDeviceUserImportService::class);
    }

    /**
     * @param  list<int>  $pins
     * @return list<array<string, string>>
     */
    private function rows(array $pins): array
    {
        return array_map(fn (int $pin): array => [
            'pin' => (string) $pin,
            'name' => 'User '.$pin,
        ], $pins);
    }

    /**
     * @param  list<int>  $pins
     */
    private function seedRoster(AttendanceDevice $device, array $pins): void
    {
        foreach ($pins as $pin) {
            $this->seedRosterWithName($pin, 'User '.$pin);
        }
    }

    private function seedRosterWithName(int $pin, string $name): void
    {
        ZktecoDeviceUser::query()->create([
            'device_sn' => self::DEVICE_SN,
            'pin' => $pin,
            'employee_id' => $pin,
            'name' => $name,
            'status' => 'active',
        ]);
    }

    private function activeRosterCount(): int
    {
        return ZktecoDeviceUser::query()
            ->where('device_sn', self::DEVICE_SN)
            ->where('status', '!=', 'deleted')
            ->count();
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

    private function appUser(): User
    {
        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $this->actingAs($user);

        return $user;
    }
}
