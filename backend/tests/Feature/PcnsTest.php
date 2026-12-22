<?php

namespace Tests\Feature;

use App\Livewire\Pcns\InboxPage;
use App\Livewire\Pcns\RulesPage;
use App\Models\User;
use App\Pcns\Events;
use App\Pcns\Outbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * PCNS integration: outbox/dedupe/reminders, both detectors, rule CRUD with
 * optimistic versioning and permissions, retry byte-signatures, inbox proxy
 * identity, registry/catalog sync, sandbox/disabled modes, the Livewire pages
 * and the topbar bell.
 *
 * SQLite in-memory (see phpunit.xml), HTTP faked — no hub is contacted.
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
            'pcns.key' => (string) Str::uuid(),
            'pcns.secret' => bin2hex(random_bytes(32)),
            'pcns.url' => 'http://127.0.0.1:8014',
            'pcns.origin' => 'http://127.0.0.1:8095',
            'pcns.company_ref' => '1',
            // Deterministic detectors: no cutoff window, no weekend skip.
            'pcns.absent.cutoff' => '00:00',
            'pcns.absent.skip_weekend' => false,
            'pcns.offline.grace_minutes' => 15,
            'devices.presence.zkteco_online_minutes' => 2,
            'devices.presence.hikvision_online_minutes' => 10,
        ]);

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
            'updated_at' => now(),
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
        $this->assertDatabaseCount('pcns_outbox', 0);

        // The terminal goes quiet; the same log now makes it offline.
        $this->travel(30)->minutes();
        $this->artisan('pcns:scan')->assertSuccessful();
        $this->assertDatabaseCount('pcns_outbox', 1);
        $this->assertDatabaseHas('pcns_outbox', ['event_key' => $event, 'status' => 'pending']);

        $payload = json_decode((string) DB::table('pcns_outbox')->value('payload'), true);
        $this->assertSame((string) config('pcns.app'), $payload['application']);
        $this->assertSame($event, $payload['event_type']);
        $this->assertSame('device', $payload['record']['type']);
        $this->assertSame((string) $this->deviceId, $payload['record']['id']);
        $this->assertSame($payload['record']['id'], $payload['link']['record_id']);
        $this->assertSame(Events::deviceRoute(), $payload['link']['route_key']);
        $this->assertSame('1', $payload['company_ref']);
        $this->assertSame([$this->superAdmin->id, $this->operator->id], array_column($payload['recipients'], 'user_id'));
        $this->assertStringContainsString('Main Gate', $payload['notification']['body']['en']);
        $this->assertArrayHasKey('bn', $payload['notification']['title']);

        // Same episode, same dedupe suffix: no second notification.
        $this->artisan('pcns:scan')->assertSuccessful();
        $this->assertDatabaseCount('pcns_outbox', 1);

        // Reminders: a rule with reminder_minutes re-notifies on the next window.
        $this->travel(20)->minutes();
        $this->artisan('pcns:reminders')->assertSuccessful();
        $this->assertDatabaseCount('pcns_outbox', 2);

        // A device that comes back and drops again starts a new episode.
        $this->travel(5)->minutes();
        $this->zktecoRawLog(0);
        $this->artisan('pcns:scan')->assertSuccessful();
        $this->assertDatabaseCount('pcns_outbox', 2);
        $this->travel(40)->minutes();
        $this->artisan('pcns:scan')->assertSuccessful();
        $this->assertSame(3, DB::table('pcns_outbox')->where('event_key', $event)->count());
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
        $this->assertSame(2, DB::table('pcns_outbox')->where('event_key', Events::deviceEvent())->count());
        $rows = DB::table('pcns_outbox')->where('event_key', $absent)->get();
        $this->assertCount(1, $rows);
        $payload = json_decode((string) $rows[0]->payload, true);
        $this->assertSame('employee', $payload['record']['type']);
        $this->assertSame('502', $payload['record']['id']);
        $this->assertSame(Events::employeeRoute(), $payload['link']['route_key']);
        $this->assertStringContainsString('Karim Mia', $payload['notification']['body']['en']);

        // Dedupe suffix is absent:{date}: a second scan changes nothing.
        $this->artisan('pcns:scan')->assertSuccessful();
        $this->assertSame(1, DB::table('pcns_outbox')->where('event_key', $absent)->count());

        // No attendance rows at all: the punch feed is treated as down and the
        // absent sweep stands down instead of flagging the whole roster.
        DB::table('pcns_outbox')->delete();
        DB::table('pcns_dedupe')->delete();
        DB::table('new_attendance_requests')->delete();
        $this->artisan('pcns:scan')->assertSuccessful();
        $this->assertSame(0, DB::table('pcns_outbox')->where('event_key', $absent)->count());
    }

    public function test_rollback_dedupe_and_disabled_modes(): void
    {
        $event = Events::deviceEvent();
        $this->enableRules($event);
        $record = Events::device($this->deviceId);
        $this->assertNotNull($record);

        DB::beginTransaction();
        Outbox::emit($event, $record, ['dedupe_suffix' => 'offline:test']);
        $this->assertDatabaseCount('pcns_outbox', 1);
        DB::rollBack();
        $this->assertDatabaseCount('pcns_outbox', 0);

        DB::transaction(function () use ($event, $record) {
            Outbox::emit($event, $record, ['dedupe_suffix' => 'offline:test']);
            Outbox::emit($event, $record, ['dedupe_suffix' => 'offline:test']);
        });
        $this->assertDatabaseCount('pcns_outbox', 1);

        config(['pcns.sandbox' => true]);
        DB::transaction(fn () => Outbox::emit($event, $record, ['dedupe_suffix' => 'offline:sandbox']));
        $this->assertDatabaseHas('pcns_outbox', ['status' => 'sandbox']);
        $this->assertFalse(Outbox::dispatchOne(true));

        config(['pcns.enabled' => false]);
        DB::transaction(fn () => Outbox::emit($event, $record, ['dedupe_suffix' => 'offline:off']));
        $this->assertDatabaseCount('pcns_outbox', 2);
        Http::assertNothingSent();
    }

    public function test_retry_preserves_bytes_and_signature(): void
    {
        $event = Events::deviceEvent();
        $this->enableRules($event);
        DB::transaction(fn () => Outbox::emit($event, Events::device($this->deviceId), ['dedupe_suffix' => 'offline:retry']));
        $row = DB::table('pcns_outbox')->first();

        Http::fakeSequence()
            ->push([], 503)
            ->push(['success' => true, 'data' => ['event_id' => $row->event_uuid]], 200);

        Outbox::dispatchOne();
        $this->assertDatabaseHas('pcns_outbox', ['status' => 'pending', 'attempts' => 1]);
        $this->travel(2)->minutes();
        Outbox::dispatchOne();
        $this->assertDatabaseHas('pcns_outbox', ['status' => 'sent', 'attempts' => 2]);

        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);
        foreach ($recorded as [$request]) {
            $this->assertSame($row->payload, $request->body());
            $expected = 'sha256='.hash_hmac(
                'sha256',
                $request->header('X-PCNS-Timestamp')[0].'.'.$row->payload,
                config('pcns.secret'),
            );
            $this->assertSame($expected, $request->header('X-PCNS-Signature')[0]);
            $this->assertSame($row->event_uuid, $request->header('Idempotency-Key')[0]);
        }
    }

    public function test_inbox_proxy_uses_authenticated_identity_and_single_company(): void
    {
        Http::fake([
            '*/api/v1/notifications/99/read' => Http::response(['message' => 'not found'], 404),
            '*/api/v1/notifications/12/read' => Http::response(['success' => true]),
        ]);
        $this->actingAs($this->superAdmin)->patchJson('/pcns/inbox/12/read')->assertOk();

        Http::assertSent(function ($request) {
            $jwt = substr($request->header('Authorization')[0], 7);
            $claims = json_decode(base64_decode(strtr(explode('.', $jwt)[0], '-_', '+/')), true);

            return $claims['sub'] === $this->superAdmin->id
                && $claims['company_refs'] === ['1']
                && $claims['app'] === config('pcns.app')
                && str_ends_with($request->url(), '/api/v1/notifications/12/read');
        });

        // Single-company instance: asking for another company is forbidden.
        $this->actingAs($this->superAdmin)->getJson('/pcns/inbox?company=2')->assertForbidden();

        // Another user's notification is a hub 404, passed through unchanged.
        $this->actingAs($this->superAdmin)->patchJson('/pcns/inbox/99/read')->assertNotFound();

        // Unread count is proxied as the same identity.
        Http::fake(['*/api/v1/notifications/unread-count' => Http::response(['data' => ['unread' => 3]])]);
        $this->actingAs($this->superAdmin)
            ->getJson('/pcns/inbox/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread', 3);
    }

    public function test_rule_preview_version_and_permissions(): void
    {
        $path = '/pcns/rules';
        $ruleId = (int) DB::table('pcns_rules')->where('event_key', Events::deviceEvent())->value('id');

        Http::fake([
            '*/api/v1/routes/resolve*' => Http::response([
                'data' => ['url' => config('pcns.origin').'/machines-attendance/attendance-devices/'.$this->deviceId],
            ]),
        ]);

        $this->actingAs($this->superAdmin)->getJson($path)
            ->assertOk()
            ->assertJsonCount(2, 'rules')
            ->assertJsonCount(2, 'events');

        $this->actingAs($this->superAdmin)
            ->postJson($path.'/'.$ruleId.'/preview', ['record_id' => $this->deviceId])
            ->assertOk()
            ->assertJsonPath('recipients.0.id', $this->superAdmin->id)
            ->assertJsonPath('matches', true);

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

        // Resolve runs the record check first, then asks the hub for the path.
        $this->actingAs($this->supervisor->fresh())
            ->getJson('/pcns/inbox/resolve?record_id='.$this->deviceId.'&route_key='.Events::deviceRoute())
            ->assertOk()
            ->assertJsonPath('path', '/machines-attendance/attendance-devices/'.$this->deviceId);
    }

    public function test_resolve_rejects_records_outside_the_users_sector(): void
    {
        $supervisor = User::factory()->create(['status' => true]);
        $role = Role::query()->create(['name' => 'Store Viewer', 'guard_name' => 'web']);
        $role->givePermissionTo('attendance.devices.view');
        $supervisor->assignRole($role);
        DB::table('user_manages_sectors')->insert(['user_id' => $supervisor->id, 'sector_id' => 11]);

        Http::fake([
            '*/api/v1/routes/resolve*' => Http::response([
                'data' => ['url' => config('pcns.origin').'/machines-attendance/attendance-devices/'.$this->deviceId],
            ]),
        ]);

        // Device is in sector 11, which this user manages — the hub resolves the path.
        $this->actingAs($supervisor)
            ->getJson('/pcns/inbox/resolve?record_id='.$this->deviceId.'&route_key='.Events::deviceRoute())
            ->assertOk()
            ->assertJsonPath('path', '/machines-attendance/attendance-devices/'.$this->deviceId);

        // The Hikvision terminal is in sector 12: no access, and no hub call.
        $before = count(Http::recorded());
        $this->actingAs($supervisor)
            ->getJson('/pcns/inbox/resolve?record_id='.$this->hikvisionDeviceId.'&route_key='.Events::deviceRoute())
            ->assertForbidden();
        $this->assertCount($before, Http::recorded());

        // A route key outside the catalog is rejected by validation.
        $this->actingAs($supervisor)
            ->getJson('/pcns/inbox/resolve?record_id='.$this->deviceId.'&route_key=other.device.view')
            ->assertStatus(422);

        // A plain user without the view permission never resolves anything.
        $this->actingAs($this->plain)
            ->getJson('/pcns/inbox/resolve?record_id='.$this->deviceId.'&route_key='.Events::deviceRoute())
            ->assertForbidden();
    }

    public function test_registry_and_catalog_sync(): void
    {
        $app = (string) config('pcns.app');
        Http::fake([
            '*/api/v1/applications/'.$app.'/schema' => Http::response(['success' => true, 'data' => ['routes' => 2, 'event_types' => 2]]),
            '*/api/v1/applications/'.$app.'/catalog' => Http::response(['success' => true, 'data' => ['users' => 4, 'companies' => []]]),
        ]);

        $this->artisan('pcns:sync-registry')->assertSuccessful();
        $this->artisan('pcns:sync-catalog')->assertSuccessful();

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/applications/'.$app.'/schema')
            && count($r->data()['routes']) === 2
            && count($r->data()['event_types']) === 2
            && $r->data()['event_types'][0]['event_key'] === Events::deviceEvent());
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/applications/'.$app.'/catalog')
            && count($r->data()['users'] ?? []) === 4);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/applications/'.$app.'/catalog')
            && ($r->data()['companies'][0]['local_company_id'] ?? null) === '1');

        // Sandbox never registers anything with the hub.
        $before = count(Http::recorded());
        config(['pcns.sandbox' => true]);
        $this->artisan('pcns:sync-registry')->assertSuccessful();
        $this->artisan('pcns:sync-catalog')->assertSuccessful();
        $this->assertCount($before, Http::recorded());
    }

    public function test_inbox_page_loads_through_the_controller(): void
    {
        Http::fake([
            '*/api/v1/notifications?*' => Http::response([
                'data' => [[
                    'id' => 31,
                    'event_key' => Events::deviceEvent(),
                    'title' => ['en' => 'Device offline', 'bn' => 'ডিভাইস অফলাইন'],
                    'body' => ['en' => 'Main Gate is offline.', 'bn' => 'মেইন গেট অফলাইন।'],
                    'priority' => 'critical',
                    'route_key' => Events::deviceRoute(),
                    'record_id' => (string) $this->deviceId,
                    'read_at' => null,
                    'created_at' => now()->subMinutes(5)->toDateTimeString(),
                ]],
                'next_cursor' => 'cursor-2',
            ]),
            '*/api/v1/notifications/unread-count' => Http::response(['data' => ['unread' => 1]]),
        ]);

        Livewire::actingAs($this->superAdmin)
            ->test(InboxPage::class)
            ->assertOk()
            ->assertSet('enabled', true)
            ->assertSet('unread', 1)
            ->assertSet('manage', true)
            ->assertSet('nextCursor', 'cursor-2')
            ->assertSee('Main Gate is offline.')
            ->assertSee('Device offline');

        // Disabled integration: the page explains itself and never calls the API.
        $before = count(Http::recorded());
        config(['pcns.enabled' => false]);
        Livewire::actingAs($this->superAdmin)
            ->test(InboxPage::class)
            ->assertOk()
            ->assertSet('enabled', false)
            ->assertSee('Notifications are switched off');
        $this->assertCount($before, Http::recorded());
    }

    public function test_rules_page_requires_notification_manage(): void
    {
        Livewire::actingAs($this->superAdmin)
            ->test(RulesPage::class)
            ->assertOk()
            ->assertSet('manage', true)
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

    public function test_demo_seed_queues_one_notification(): void
    {
        $this->artisan('pcns:demo-seed')->assertSuccessful();
        $this->assertDatabaseCount('pcns_outbox', 1);
        $this->assertDatabaseHas('pcns_rules', ['event_key' => Events::deviceEvent(), 'enabled' => true]);
    }

    public function test_console_commands_are_registered(): void
    {
        $commands = Artisan::all();
        foreach ([
            'pcns:dispatch',
            'pcns:reminders',
            'pcns:scan',
            'pcns:sync-registry',
            'pcns:sync-catalog',
            'pcns:bootstrap',
            'pcns:demo-seed',
        ] as $command) {
            $this->assertArrayHasKey($command, $commands, $command.' is not registered');
        }
    }
}
