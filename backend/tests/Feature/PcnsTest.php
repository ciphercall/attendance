<?php

namespace Tests\Feature;

use App\Livewire\Pcns\InboxPage;
use App\Livewire\Pcns\RulesPage;
use App\Models\User;
use App\Pcns\Events;
use App\Pcns\Outbox;
use App\Pcns\Realtime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * PCNS embedded-notification integration: emit/dedupe/reminders, both
 * detectors, rule CRUD with optimistic versioning and permissions, the local
 * inbox (identity, filters, read state, pagination, isolation), deep-link
 * resolution, sandbox/disabled modes, the optional Reverb socket, the Livewire
 * pages and the topbar bell.
 *
 * Notifications are materialised directly into `pcns_notifications` /
 * `pcns_events` (RefreshDatabase applies both PCNS migrations), so every
 * assertion is a direct DB or endpoint assertion — no HTTP client is faked and
 * nothing is ever sent.
 *
 * SQLite in-memory (see phpunit.xml).
 */
class PcnsTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $operator;

    private User $supervisor;

    private User $plain;

    private int $deviceId;

    private int $hikvisionDeviceId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'pcns.enabled' => true,
            'pcns.sandbox' => false,
            'pcns.app' => 'attendance',
            'pcns.company_ref' => '1',
            // Realtime stays off unless a test opts in (see the Reverb test).
            'pcns.reverb_url' => null,
            'reverb.apps.apps.0.key' => null,
            'reverb.apps.apps.0.secret' => null,
            'reverb.apps.apps.0.app_id' => null,
            // Deterministic detectors: no cutoff window, no weekend skip.
            'pcns.absent.cutoff' => '00:00',
            'pcns.absent.skip_weekend' => false,
            'pcns.offline.grace_minutes' => 15,
            'devices.presence.zkteco_online_minutes' => 2,
            'devices.presence.hikvision_online_minutes' => 10,
        ]);

        // The migration seeds the default rules inside parent::setUp(), before
        // the config above, so they carry the boot-time app code. Re-key them
        // onto the code this suite runs with.
        foreach (['device.offline', 'employee.absent'] as $suffix) {
            DB::table('pcns_rules')
                ->where('event_key', 'like', '%.'.$suffix)
                ->update(['event_key' => 'attendance.'.$suffix]);
        }

        $this->superAdmin = User::factory()->create([
            'name' => 'Super Admin',
            'status' => true,
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $this->operator = User::factory()->create([
            'name' => 'Ops Admin',
            'status' => true,
            'is_super_admin' => false,
            'is_admin' => true,
        ]);
        $this->supervisor = User::factory()->create([
            'name' => 'Sector Supervisor',
            'status' => true,
            'is_super_admin' => false,
            'is_admin' => false,
        ]);
        $this->plain = User::factory()->create([
            'name' => 'Plain User',
            'status' => true,
            'is_super_admin' => false,
            'is_admin' => false,
        ]);

        $role = Role::query()->create(['name' => 'Device Supervisor', 'guard_name' => 'web']);
        foreach (['attendance.devices.view', 'attendance.employee_details.view'] as $name) {
            Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $role->givePermissionTo(['attendance.devices.view', 'attendance.employee_details.view']);
        $this->supervisor->assignRole($role);

        DB::table('erp_sectors')->insert([
            ['id' => 11, 'name' => 'Factory', 'sector_code' => 101, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 12, 'name' => 'Store', 'sector_code' => 102, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('user_manages_sectors')->insert(['user_id' => $this->supervisor->id, 'sector_id' => 11]);

        $this->deviceId = (int) DB::table('new_attendance_devices')->insertGetId([
            'device_sn' => 'ZK-101',
            'device_identifier' => 'ZK-101',
            'device_name' => 'Main Gate',
            'device_type' => 'zkteco',
            'sector_id' => 11,
            'status' => 'approved',
            'created_at' => now()->subDays(30),
            'updated_at' => now()->subDays(30),
        ]);
        $this->hikvisionDeviceId = (int) DB::table('new_attendance_devices')->insertGetId([
            'device_sn' => 'HIK-202',
            'device_identifier' => 'HIK-202',
            'device_name' => 'Store Room',
            'device_type' => 'hikvision',
            'sector_id' => 12,
            'status' => 'approved',
            'created_at' => now()->subDays(30),
            'updated_at' => now()->subDays(30),
        ]);
        // Online by default (fresh `last_seen_at`); the detector test ages it.
        DB::table('hikvision_devices')->insert([
            'attendance_device_id' => $this->hikvisionDeviceId,
            'device_id' => 'HIK-202',
            'status' => 'registered',
            'last_seen_at' => now(),
            'created_at' => now()->subDays(30),
            'updated_at' => now()->subDays(30),
        ]);

        // Approved roster: two employees, one of whom has an attendance day.
        DB::table('erp_employees')->insert([
            [
                'erp_employee_id' => 501,
                'emp_id' => 'EMP-501',
                'name' => 'Rahim Uddin',
                'employment_status' => 'approved',
                'sector_id' => 11,
                'created_at' => now()->subDays(60),
                'updated_at' => now()->subDays(60),
            ],
            [
                'erp_employee_id' => 502,
                'emp_id' => 'EMP-502',
                'name' => 'Karim Mia',
                'employment_status' => 'approved',
                'sector_id' => 12,
                'created_at' => now()->subDays(60),
                'updated_at' => now()->subDays(60),
            ],
            [
                'erp_employee_id' => 503,
                'emp_id' => 'EMP-503',
                'name' => 'Former Staff',
                'employment_status' => 'terminated',
                'sector_id' => 12,
                'created_at' => now()->subDays(60),
                'updated_at' => now()->subDays(60),
            ],
        ]);

        Http::preventStrayRequests();
    }

    private function enableRules(string $eventKey, array $overrides = []): void
    {
        DB::table('pcns_rules')->where('event_key', $eventKey)->update($overrides + ['enabled' => true]);
    }

    private function emitDevice(string $suffix): void
    {
        $event = Events::deviceEvent();
        $this->enableRules($event);
        $record = Events::device($this->deviceId);
        $this->assertNotNull($record);
        DB::transaction(static fn () => Outbox::emit($event, $record, ['dedupe_suffix' => $suffix]));
    }

    private function zktecoRawLog(int $minutesAgo): void
    {
        DB::table('zkteco_raw_logs')->insert([
            'endpoint' => '/iclock/getrequest',
            'device_sn' => 'ZK-101',
            'sn' => 'ZK-101',
            'created_at' => now()->subMinutes($minutesAgo),
            'updated_at' => now()->subMinutes($minutesAgo),
        ]);
    }

    /* ------------------------------------------------------------------ */

    public function test_event_catalog_is_prefixed_and_seeded_disabled(): void
    {
        $app = (string) config('pcns.app');
        $this->assertNotSame('', $app);

        $this->assertSame([
            $app.'.device.offline',
            $app.'.employee.absent',
        ], array_keys(Events::all()));

        foreach (Events::routes() as $routeKey => $route) {
            $this->assertStringStartsWith($app.'.', $routeKey);
            $this->assertStringContainsString('{id}', $route['url_pattern']);
        }

        // Seeded rules start disabled, with bn + en templates.
        $rules = DB::table('pcns_rules')->orderBy('id')->get();
        $this->assertCount(2, $rules);
        foreach ($rules as $rule) {
            $this->assertFalse((bool) $rule->enabled);
            $locales = DB::table('pcns_rule_messages')->where('rule_id', $rule->id)->pluck('locale')->sort()->values()->all();
            $this->assertSame(['bn', 'en'], $locales);
        }

        // Permissions are unprefixed, exist for both guards, and the migration
        // grants them to no role (only the role this test created holds grants).
        foreach (['notification.manage', 'device.offline.notify', 'employee.absent.notify'] as $permission) {
            foreach (['web', 'api'] as $guard) {
                $this->assertDatabaseHas('permissions', ['name' => $permission, 'guard_name' => $guard]);
            }
        }
        $seededGrants = DB::table('role_has_permissions as rp')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->whereIn('p.name', ['notification.manage', 'device.offline.notify', 'employee.absent.notify'])
            ->count();
        $this->assertSame(0, $seededGrants);
    }

    public function test_emit_requires_a_transaction_rolls_back_and_dedupes(): void
    {
        $event = Events::deviceEvent();
        $this->enableRules($event);
        $record = Events::device($this->deviceId);
        $this->assertNotNull($record);

        // Emitting outside a transaction is a programming error, not a silent
        // write. RefreshDatabase keeps a transaction open around the test, so
        // the connection's level counter is zeroed for this one call.
        $connection = DB::connection();
        $level = new \ReflectionProperty($connection, 'transactions');
        $open = $level->getValue($connection);
        $level->setValue($connection, 0);
        try {
            Outbox::emit($event, $record, ['dedupe_suffix' => 'offline:test']);
            $this->fail('emit() must require an open business transaction');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('PCNS requires the business transaction', $e->getMessage());
        } finally {
            $level->setValue($connection, $open);
        }

        // Inside a transaction: one pcns_events row + one row per resolved recipient.
        DB::beginTransaction();
        Outbox::emit($event, $record, ['dedupe_suffix' => 'offline:test']);
        $this->assertDatabaseCount('pcns_events', 1);
        $this->assertDatabaseCount('pcns_notifications', 2);
        foreach ([$this->superAdmin->id, $this->operator->id] as $userId) {
            $this->assertDatabaseHas('pcns_notifications', [
                'user_id' => $userId,
                'event_key' => $event,
                'schema_version' => 1,
                'record_type' => 'device',
                'record_id' => (string) $this->deviceId,
                'company_ref' => '1',
                'priority' => 'critical',
                'mandatory' => false,
                'read_at' => null,
            ]);
        }
        $this->assertDatabaseHas('pcns_events', [
            'event_key' => $event,
            'schema_version' => 1,
            'record_type' => 'device',
            'record_id' => (string) $this->deviceId,
            'company_ref' => '1',
            'recipient_count' => 2,
            'status' => 'delivered',
        ]);
        // ...and roll back with the business change (dedupe row included).
        DB::rollBack();
        $this->assertDatabaseCount('pcns_notifications', 0);
        $this->assertDatabaseCount('pcns_events', 0);
        $this->assertDatabaseCount('pcns_dedupe', 0);

        // A duplicate emit inside one transaction dedupes to a single notification set.
        DB::transaction(function () use ($event, $record) {
            Outbox::emit($event, $record, ['dedupe_suffix' => 'offline:test']);
            Outbox::emit($event, $record, ['dedupe_suffix' => 'offline:test']);
        });
        $this->assertDatabaseCount('pcns_notifications', 2);
        $this->assertDatabaseCount('pcns_events', 1);
        Http::assertNothingSent();
    }

    public function test_sandbox_and_disabled_modes(): void
    {
        $event = Events::deviceEvent();
        $this->enableRules($event);
        $record = Events::device($this->deviceId);

        // Sandbox: audit row only, no inbox rows, no realtime signal.
        config(['pcns.sandbox' => true]);
        DB::transaction(static fn () => Outbox::emit($event, $record, ['dedupe_suffix' => 'offline:sandbox']));
        $this->assertDatabaseCount('pcns_notifications', 0);
        $this->assertDatabaseHas('pcns_events', [
            'event_key' => $event,
            'record_id' => (string) $this->deviceId,
            'recipient_count' => 2,
            'status' => 'sandbox',
        ]);

        // Disabled: nothing is emitted at all.
        config(['pcns.sandbox' => false, 'pcns.enabled' => false]);
        DB::transaction(static fn () => Outbox::emit($event, $record, ['dedupe_suffix' => 'offline:off']));
        $this->assertDatabaseCount('pcns_notifications', 0);
        $this->assertDatabaseCount('pcns_events', 1);
        Http::assertNothingSent();
    }

    public function test_device_offline_detector_dedupes_episode_and_reminds(): void
    {
        // Keep this test about the ZKTeco terminal only.
        DB::table('hikvision_devices')->delete();
        DB::table('new_attendance_devices')->where('id', $this->hikvisionDeviceId)->delete();

        $event = Events::deviceEvent();
        $this->enableRules($event, ['reminder_minutes' => 10, 'cooldown' => 0]);

        // Online terminal: fresh /iclock log inside the 2 minute window.
        $this->zktecoRawLog(1);
        $this->artisan('pcns:scan')->assertSuccessful();
        $this->assertDatabaseCount('pcns_events', 0);
        $this->assertDatabaseCount('pcns_notifications', 0);

        // The terminal goes quiet; the same log now makes it offline.
        $this->travel(30)->minutes();
        $this->artisan('pcns:scan')->assertSuccessful();
        $this->assertDatabaseCount('pcns_events', 1);
        $this->assertDatabaseHas('pcns_events', [
            'event_key' => $event,
            'schema_version' => 1,
            'record_type' => 'device',
            'record_id' => (string) $this->deviceId,
            'company_ref' => '1',
            'recipient_count' => 2,
            'status' => 'delivered',
        ]);
        $this->assertDatabaseCount('pcns_notifications', 2);
        foreach ([$this->superAdmin->id, $this->operator->id] as $userId) {
            $row = DB::table('pcns_notifications')
                ->where('user_id', $userId)
                ->where('event_key', $event)
                ->first();
            $this->assertNotNull($row);
            $this->assertSame('critical', $row->priority);
            $title = json_decode((string) $row->title, true);
            $body = json_decode((string) $row->body, true);
            $this->assertSame('Device offline', $title['en']);
            $this->assertArrayHasKey('bn', $title);
            $this->assertStringContainsString('Main Gate', $body['en']);
            $this->assertStringContainsString('ZK-101', $body['en']);
        }

        // Same episode, same dedupe suffix: no second notification.
        $this->artisan('pcns:scan')->assertSuccessful();
        $this->assertDatabaseCount('pcns_events', 1);
        $this->assertDatabaseCount('pcns_notifications', 2);

        // Reminders: a rule with reminder_minutes re-notifies on the next window.
        $this->travel(20)->minutes();
        $this->artisan('pcns:reminders')->assertSuccessful();
        $this->assertDatabaseCount('pcns_events', 2);
        $this->assertDatabaseCount('pcns_notifications', 4);

        // A device that comes back and drops again starts a new episode.
        $this->travel(5)->minutes();
        $this->zktecoRawLog(0);
        $this->artisan('pcns:scan')->assertSuccessful();
        $this->assertDatabaseCount('pcns_events', 2);
        $this->travel(40)->minutes();
        $this->artisan('pcns:scan')->assertSuccessful();
        $this->assertSame(3, DB::table('pcns_events')->where('event_key', $event)->count());
        $this->assertSame(6, DB::table('pcns_notifications')->where('event_key', $event)->count());
        Http::assertNothingSent();
    }

    public function test_hikvision_last_seen_and_employee_absent_detectors(): void
    {
        $absent = Events::absentEvent();
        $this->enableRules($absent);
        $this->enableRules(Events::deviceEvent());

        // The Hikvision terminal stopped pushing 90 minutes ago: offline.
        DB::table('hikvision_devices')->update(['last_seen_at' => now()->subMinutes(90)]);
        $this->assertFalse(Events::deviceOnline((object) [
            'id' => $this->hikvisionDeviceId,
            'device_type' => 'hikvision',
            'device_sn' => 'HIK-202',
        ]));

        // One attendance day exists, so the scan is not skipped as "feed down".
        DB::table('new_attendance_requests')->insert([
            'employee_id' => 501,
            'sector_id' => 11,
            'device_type' => 'zkteco',
            'request_date' => now()->toDateString(),
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('pcns:scan')->assertSuccessful();

        // Both terminals are offline now, and employee 502 is absent
        // (501 has an attendance day, 503 is terminated).
        $this->assertSame(2, DB::table('pcns_events')->where('event_key', Events::deviceEvent())->count());
        $this->assertSame(4, DB::table('pcns_notifications')->where('event_key', Events::deviceEvent())->count());

        $rows = DB::table('pcns_events')->where('event_key', $absent)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('employee', $rows[0]->record_type);
        $this->assertSame('502', $rows[0]->record_id);
        $this->assertSame('1', $rows[0]->company_ref);
        $this->assertSame(2, (int) $rows[0]->recipient_count);
        $this->assertSame('delivered', $rows[0]->status);

        $notifications = DB::table('pcns_notifications')->where('event_key', $absent)->get();
        $this->assertCount(2, $notifications);
        $first = $notifications->first();
        $this->assertSame('normal', $first->priority);
        $title = json_decode((string) $first->title, true);
        $body = json_decode((string) $first->body, true);
        $this->assertSame('Employee absent', $title['en']);
        $this->assertArrayHasKey('bn', $body);
        $this->assertStringContainsString('Karim Mia', $body['en']);

        // Dedupe suffix is absent:{date}: a second scan changes nothing.
        $this->artisan('pcns:scan')->assertSuccessful();
        $this->assertSame(1, DB::table('pcns_events')->where('event_key', $absent)->count());
        $this->assertSame(2, DB::table('pcns_notifications')->where('event_key', $absent)->count());

        // No attendance rows at all: the punch feed is treated as down and the
        // absent sweep stands down instead of flagging the whole roster.
        DB::table('pcns_notifications')->delete();
        DB::table('pcns_events')->delete();
        DB::table('pcns_dedupe')->delete();
        DB::table('new_attendance_requests')->delete();
        $this->artisan('pcns:scan')->assertSuccessful();
        $this->assertSame(0, DB::table('pcns_events')->where('event_key', $absent)->count());
        $this->assertSame(0, DB::table('pcns_notifications')->where('event_key', $absent)->count());
        Http::assertNothingSent();
    }

    public function test_inbox_lists_filters_and_marks_read(): void
    {
        $event = Events::deviceEvent();
        $this->emitDevice('offline:inbox');
        $row = DB::table('pcns_notifications')->where('user_id', $this->superAdmin->id)->first();
        $this->assertNotNull($row);

        $this->actingAs($this->superAdmin)
            ->getJson('/pcns/inbox')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $row->id)
            ->assertJsonPath('data.0.user_id', $this->superAdmin->id)
            ->assertJsonPath('data.0.event_key', $event)
            ->assertJsonPath('data.0.schema_version', 1)
            ->assertJsonPath('data.0.route_key', Events::deviceRoute())
            ->assertJsonPath('data.0.record_type', 'device')
            ->assertJsonPath('data.0.record_id', (string) $this->deviceId)
            ->assertJsonPath('data.0.company_ref', '1')
            ->assertJsonPath('data.0.priority', 'critical')
            ->assertJsonPath('data.0.mandatory', false)
            ->assertJsonPath('data.0.unread', true)
            ->assertJsonPath('data.0.title.en', 'Device offline')
            ->assertJsonPath('data.0.title.bn', 'ডিভাইস অফলাইন')
            ->assertJsonPath('data.0.body.en', 'Device Main Gate (ZK-101) is offline.');

        $this->actingAs($this->superAdmin)->getJson('/pcns/inbox/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread', 1);
        $this->actingAs($this->superAdmin)->getJson('/pcns/inbox?priority=critical')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->actingAs($this->superAdmin)->getJson('/pcns/inbox?priority=low')
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->actingAs($this->superAdmin)->getJson('/pcns/inbox?company=1')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->actingAs($this->superAdmin)->getJson('/pcns/inbox?unread=1')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->actingAs($this->superAdmin)->getJson('/pcns/inbox?user_id=2')
            ->assertStatus(422);

        // Single-company instance: asking for another company is forbidden.
        $this->actingAs($this->superAdmin)->getJson('/pcns/inbox?company=2')->assertForbidden();

        // Marking read is idempotent and drops the unread counter.
        $this->actingAs($this->superAdmin)->patchJson('/pcns/inbox/'.$row->id.'/read')
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->actingAs($this->superAdmin)->patchJson('/pcns/inbox/'.$row->id.'/read')
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->actingAs($this->superAdmin)->getJson('/pcns/inbox/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread', 0);
        $this->actingAs($this->superAdmin)->getJson('/pcns/inbox?unread=1')
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->actingAs($this->superAdmin)->patchJson('/pcns/inbox/99999/read')->assertNotFound();

        // Read-all only touches the unread rows and reports through_id.
        $deviceRecord = Events::device($this->deviceId);
        DB::transaction(static fn () => Outbox::emit($event, $deviceRecord, ['dedupe_suffix' => 'offline:second']));
        $second = DB::table('pcns_notifications')
            ->where('user_id', $this->superAdmin->id)
            ->orderByDesc('id')
            ->first();
        $this->actingAs($this->superAdmin)->postJson('/pcns/inbox/read-all')
            ->assertOk()
            ->assertJsonPath('data.updated', 1)
            ->assertJsonPath('data.through_id', $second->id);
        $this->actingAs($this->superAdmin)->getJson('/pcns/inbox/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread', 0);
        $this->assertNotNull(DB::table('pcns_notifications')->where('id', $second->id)->value('read_at'));

        // Cursor pagination walks the inbox newest-first.
        foreach ([3, 2, 1] as $i) {
            DB::table('pcns_notifications')->insert([
                'user_id' => $this->superAdmin->id,
                'event_key' => $event,
                'schema_version' => 1,
                'record_type' => 'device',
                'record_id' => (string) (10 + $i),
                'company_ref' => '1',
                'title' => json_encode(['en' => 'Row '.$i, 'bn' => 'Row '.$i]),
                'body' => json_encode(['en' => 'Body '.$i, 'bn' => 'Body '.$i]),
                'priority' => 'normal',
                'mandatory' => false,
                'created_at' => now()->subMinutes($i),
                'updated_at' => now()->subMinutes($i),
            ]);
        }
        $first = $this->actingAs($this->superAdmin)->getJson('/pcns/inbox?limit=2')
            ->assertOk()
            ->assertJsonCount(2, 'data');
        $cursor = $first->json('next_cursor');
        $this->assertNotNull($cursor);
        $next = $this->actingAs($this->superAdmin)->getJson('/pcns/inbox?limit=2&cursor='.urlencode($cursor))
            ->assertOk()
            ->assertJsonCount(2, 'data');
        $this->assertNotNull($next->json('data.0.id'));
        Http::assertNothingSent();
    }

    public function test_inbox_isolation_between_users(): void
    {
        $this->emitDevice('offline:isolation');
        $row = DB::table('pcns_notifications')->where('user_id', $this->superAdmin->id)->first();
        $this->assertNotNull($row);

        // The plain user is not an approver, so they got no row and can neither
        // see nor mark the super admin's row.
        $this->actingAs($this->plain)->getJson('/pcns/inbox')
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->actingAs($this->plain)->getJson('/pcns/inbox/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread', 0);
        $this->actingAs($this->plain)->patchJson('/pcns/inbox/'.$row->id.'/read')->assertNotFound();
        $this->actingAs($this->plain)->postJson('/pcns/inbox/read-all')
            ->assertOk()
            ->assertJsonPath('data.updated', 0)
            ->assertJsonPath('data.through_id', 0);
        $this->assertNull(DB::table('pcns_notifications')->where('id', $row->id)->value('read_at'));
        Http::assertNothingSent();
    }

    public function test_resolve_link_checks_route_record_and_access(): void
    {
        $routeKey = Events::deviceRoute();
        $expected = str_replace('{id}', (string) $this->deviceId, Events::routes()[$routeKey]['url_pattern']);
        $this->assertSame('/machines-attendance/attendance-devices/'.$this->deviceId, $expected);

        // The path comes from the local route registry (Events::routes()).
        $this->actingAs($this->superAdmin)
            ->getJson('/pcns/inbox/resolve?record_id='.$this->deviceId.'&route_key='.$routeKey)
            ->assertOk()
            ->assertExactJson(['path' => $expected]);
        $this->actingAs($this->superAdmin)
            ->getJson('/pcns/inbox/resolve?record_id=501&route_key='.Events::employeeRoute())
            ->assertOk()
            ->assertExactJson(['path' => '/machines-attendance/employee-attendance/501']);

        // A route key outside the catalog or a non-numeric id is rejected by validation.
        $this->actingAs($this->superAdmin)
            ->getJson('/pcns/inbox/resolve?record_id='.$this->deviceId.'&route_key=other.device.view')
            ->assertStatus(422);
        $this->actingAs($this->superAdmin)
            ->getJson('/pcns/inbox/resolve?record_id=abc&route_key='.$routeKey)
            ->assertStatus(422);

        // Sector supervisor: the sector 11 device resolves, the sector 12
        // Hikvision terminal is forbidden.
        $this->actingAs($this->supervisor)
            ->getJson('/pcns/inbox/resolve?record_id='.$this->deviceId.'&route_key='.$routeKey)
            ->assertOk()
            ->assertExactJson(['path' => $expected]);
        $this->actingAs($this->supervisor)
            ->getJson('/pcns/inbox/resolve?record_id='.$this->hikvisionDeviceId.'&route_key='.$routeKey)
            ->assertForbidden();

        // A plain user without the view permission never resolves anything.
        $this->actingAs($this->plain)
            ->getJson('/pcns/inbox/resolve?record_id='.$this->deviceId.'&route_key='.$routeKey)
            ->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_rule_preview_version_and_permissions(): void
    {
        $path = '/pcns/rules';
        $ruleId = (int) DB::table('pcns_rules')->where('event_key', Events::deviceEvent())->value('id');

        $this->actingAs($this->superAdmin)->getJson($path)
            ->assertOk()
            ->assertJsonCount(2, 'rules')
            ->assertJsonCount(2, 'events')
            ->assertJsonPath('paused', false)
            ->assertJsonPath('outbox', []);

        $this->actingAs($this->superAdmin)
            ->postJson($path.'/'.$ruleId.'/preview', ['record_id' => $this->deviceId])
            ->assertOk()
            ->assertJsonPath('recipients.0.id', $this->superAdmin->id)
            ->assertJsonPath('matches', true);

        // The seeded device rule is `critical`: a super admin may edit it.
        $this->actingAs($this->superAdmin)
            ->patchJson($path.'/'.$ruleId, ['version' => 1, 'priority' => 'low'])
            ->assertOk()
            ->assertJsonPath('version', 2);

        $this->actingAs($this->superAdmin)
            ->patchJson($path.'/'.$ruleId, ['version' => 1])
            ->assertStatus(409);

        $this->assertDatabaseCount('pcns_rule_audit', 1);

        // `is_admin` alone never grants rule management: it needs a super admin
        // or the explicit notification.manage permission.
        $this->actingAs($this->operator)->getJson($path)->assertForbidden();
        $this->actingAs($this->supervisor)->getJson($path)->assertForbidden();

        $managerRole = Role::query()->create(['name' => 'Notification Manager', 'guard_name' => 'web']);
        $managerRole->givePermissionTo('notification.manage');
        $this->supervisor->assignRole($managerRole);
        $this->actingAs($this->supervisor->fresh())->getJson($path)->assertOk();
        Http::assertNothingSent();
    }

    public function test_critical_rule_is_super_admin_only(): void
    {
        $deviceRuleId = (int) DB::table('pcns_rules')->where('event_key', Events::deviceEvent())->value('id');
        $absentRuleId = (int) DB::table('pcns_rules')->where('event_key', Events::absentEvent())->value('id');
        $this->assertSame('critical', DB::table('pcns_rules')->where('id', $deviceRuleId)->value('priority'));

        $managerRole = Role::query()->create(['name' => 'Notification Manager', 'guard_name' => 'web']);
        $managerRole->givePermissionTo('notification.manage');
        $this->supervisor->assignRole($managerRole);
        $manager = $this->supervisor->fresh();

        // A manager can open the rules screen, but not rewrite the critical rule.
        $this->actingAs($manager)->getJson('/pcns/rules')->assertOk();
        $this->actingAs($manager)
            ->patchJson('/pcns/rules/'.$deviceRuleId, ['version' => 1, 'priority' => 'high'])
            ->assertForbidden();
        $this->assertSame('critical', DB::table('pcns_rules')->where('id', $deviceRuleId)->value('priority'));

        // A non-critical rule is editable by the same manager.
        $this->actingAs($manager)
            ->patchJson('/pcns/rules/'.$absentRuleId, ['version' => 1, 'priority' => 'low'])
            ->assertOk()
            ->assertJsonPath('version', 2);
        $this->assertDatabaseCount('pcns_rule_audit', 1);
        Http::assertNothingSent();
    }

    public function test_context_and_socket_stay_local_without_reverb(): void
    {
        $this->actingAs($this->superAdmin)->getJson('/pcns/context')
            ->assertOk()
            ->assertJsonPath('socket', false)
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('sandbox', false)
            ->assertJsonPath('manage', true)
            ->assertJsonPath('app', 'attendance')
            ->assertJsonCount(2, 'events');

        $this->actingAs($this->superAdmin)->getJson('/pcns/socket-token')
            ->assertOk()
            ->assertJsonPath('user_id', $this->superAdmin->id)
            ->assertJsonPath('socket', false)
            ->assertJsonPath('token', null)
            ->assertJsonPath('url', null)
            ->assertJsonPath('key', null)
            ->assertJsonPath('channel', 'private-user.'.$this->superAdmin->id);

        // Without a configured Reverb app the socket cannot be authorized.
        $this->actingAs($this->superAdmin)
            ->postJson('/pcns/socket-authorize', ['socket_id' => '123.456', 'token' => 'x'])
            ->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_reverb_socket_token_and_authorize(): void
    {
        config([
            'reverb.apps.apps.0.key' => 'test-key',
            'reverb.apps.apps.0.secret' => 'test-secret',
            'reverb.apps.apps.0.app_id' => '42',
            'pcns.reverb_url' => 'ws://127.0.0.1:8080',
        ]);

        $this->actingAs($this->superAdmin)->getJson('/pcns/context')
            ->assertOk()
            ->assertJsonPath('socket', true);

        $response = $this->actingAs($this->superAdmin)->getJson('/pcns/socket-token')
            ->assertOk()
            ->assertJsonPath('socket', true)
            ->assertJsonPath('url', 'ws://127.0.0.1:8080')
            ->assertJsonPath('key', 'test-key')
            ->assertJsonPath('channel', 'private-user.'.$this->superAdmin->id);
        $token = $response->json('token');
        $this->assertIsString($token);
        $this->assertNotSame('', $token);

        $this->actingAs($this->superAdmin)
            ->postJson('/pcns/socket-authorize', ['socket_id' => '123.456', 'token' => $token])
            ->assertOk()
            ->assertExactJson([
                'auth' => 'test-key:'.hash_hmac('sha256', '123.456:private-user.'.$this->superAdmin->id, 'test-secret'),
            ]);

        // Tampered token and another user's token are both rejected.
        $this->actingAs($this->superAdmin)
            ->postJson('/pcns/socket-authorize', ['socket_id' => '123.456', 'token' => $token.'x'])
            ->assertForbidden();
        $other = Realtime::token($this->operator);
        $this->actingAs($this->superAdmin)
            ->postJson('/pcns/socket-authorize', ['socket_id' => '123.456', 'token' => $other])
            ->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_inbox_page_loads_local_rows_through_the_controller(): void
    {
        $event = Events::deviceEvent();
        $this->emitDevice('offline:page');

        // Enough older rows to force a second page (PAGE_SIZE per page).
        for ($i = 0; $i < InboxPage::PAGE_SIZE; $i++) {
            DB::table('pcns_notifications')->insert([
                'user_id' => $this->superAdmin->id,
                'event_key' => $event,
                'schema_version' => 1,
                'record_type' => 'device',
                'record_id' => (string) (500 + $i),
                'company_ref' => '1',
                'title' => json_encode(['en' => 'Older row '.$i, 'bn' => 'Older row '.$i]),
                'body' => json_encode(['en' => 'Older body '.$i, 'bn' => 'Older body '.$i]),
                'priority' => 'normal',
                'mandatory' => false,
                'created_at' => now()->subMinutes($i + 1),
                'updated_at' => now()->subMinutes($i + 1),
            ]);
        }

        $component = Livewire::actingAs($this->superAdmin)
            ->test(InboxPage::class)
            ->assertOk()
            ->assertSet('enabled', true)
            ->assertSet('unread', InboxPage::PAGE_SIZE + 1)
            ->assertSet('manage', true)
            ->assertSee('Device Main Gate (ZK-101) is offline.')
            ->assertSee('Device offline');
        $this->assertNotEmpty($component->get('nextCursor'));

        // Disabled integration: the page explains itself and loads no rows.
        config(['pcns.enabled' => false]);
        Livewire::actingAs($this->superAdmin)
            ->test(InboxPage::class)
            ->assertOk()
            ->assertSet('enabled', false)
            ->assertSet('items', [])
            ->assertSee('Notifications are switched off');
        Http::assertNothingSent();
    }

    public function test_rules_page_requires_notification_manage(): void
    {
        Livewire::actingAs($this->superAdmin)
            ->test(RulesPage::class)
            ->assertOk()
            ->assertSet('manage', true)
            ->assertSet('paused', false)
            ->assertSet('outbox', [])
            ->assertSee('Notification rules');

        Livewire::actingAs($this->operator)->test(RulesPage::class)->assertForbidden();
        Livewire::actingAs($this->supervisor)->test(RulesPage::class)->assertForbidden();

        // Route-level guard mirrors the component guard.
        $this->actingAs($this->operator)->get('/notifications/rules')->assertForbidden();
        $this->actingAs($this->superAdmin)->get('/notifications/rules')->assertOk();
    }

    public function test_rules_page_saves_with_version_and_preserves_audit(): void
    {
        $ruleId = (int) DB::table('pcns_rules')->where('event_key', Events::deviceEvent())->value('id');

        Livewire::actingAs($this->superAdmin)
            ->test(RulesPage::class)
            ->call('selectRule', $ruleId)
            ->assertSet('form.id', $ruleId)
            ->set('form.priority', 'high')
            ->set('form.enabled', true)
            ->set('form.messages.en.title', 'Terminal offline')
            ->set('form.messages.bn.title', 'টার্মিনাল অফলাইন')
            ->call('save')
            ->assertSet('error', '')
            ->assertSet('form.enabled', true)
            ->assertSet('form.version', 2);

        $this->assertDatabaseHas('pcns_rules', ['id' => $ruleId, 'priority' => 'high', 'enabled' => true, 'version' => 2]);
        $this->assertDatabaseCount('pcns_rule_audit', 1);

        // A placeholder outside the event allowlist is refused.
        Livewire::actingAs($this->superAdmin)
            ->test(RulesPage::class)
            ->call('selectRule', $ruleId)
            ->set('form.messages.en.body', 'Bad {employee_name} placeholder')
            ->call('save')
            ->assertSet('error', fn ($value) => $value !== '');
        $this->assertDatabaseCount('pcns_rule_audit', 1);
    }

    public function test_topbar_bell_renders_demo_list_when_disabled(): void
    {
        config(['pcns.enabled' => false]);

        $response = $this->actingAs($this->superAdmin)->get('/notifications')->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('pcnsBell(', $html);
        $this->assertStringContainsString('pcns-bell', $html);
        $this->assertStringContainsString('Demo', $html);
        $this->assertStringContainsString('Main gate terminal (ZK-101)', $html);
        $this->assertStringContainsString(route('pcns.notifications'), $html);
    }

    public function test_notification_deep_link_pages_render_for_their_record(): void
    {
        $this->actingAs($this->superAdmin)
            ->get('/machines-attendance/attendance-devices/'.$this->deviceId)
            ->assertOk()
            ->assertSee('Main Gate')
            ->assertSee('ZK-101');

        $this->actingAs($this->superAdmin)
            ->get('/machines-attendance/employee-attendance/501')
            ->assertOk()
            ->assertSee('Rahim Uddin')
            ->assertSee('EMP-501');

        $this->actingAs($this->superAdmin)
            ->get('/machines-attendance/attendance-devices/999999')
            ->assertNotFound();

        // The supervisor's sector scope is enforced on the same pages.
        $this->actingAs($this->supervisor)
            ->get('/machines-attendance/attendance-devices/'.$this->deviceId)
            ->assertOk();
        $this->actingAs($this->supervisor)
            ->get('/machines-attendance/attendance-devices/'.$this->hikvisionDeviceId)
            ->assertNotFound();
    }

    public function test_demo_seed_writes_a_local_inbox_row(): void
    {
        $this->artisan('pcns:demo-seed')->assertSuccessful();

        $this->assertDatabaseHas('pcns_rules', ['event_key' => Events::deviceEvent(), 'enabled' => true]);
        $this->assertDatabaseHas('pcns_notifications', [
            'user_id' => $this->superAdmin->id,
            'event_key' => Events::deviceEvent(),
            'record_type' => 'device',
            'record_id' => (string) $this->deviceId,
        ]);
        $this->assertDatabaseHas('pcns_events', [
            'event_key' => Events::deviceEvent(),
            'record_id' => (string) $this->deviceId,
            'status' => 'delivered',
        ]);
        Http::assertNothingSent();
    }

    public function test_console_commands_are_registered(): void
    {
        $commands = Artisan::all();
        foreach (['pcns:reminders', 'pcns:scan', 'pcns:demo-seed'] as $command) {
            $this->assertArrayHasKey($command, $commands, $command.' is not registered');
        }
    }
}
