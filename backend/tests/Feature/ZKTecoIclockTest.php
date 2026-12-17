<?php

namespace Tests\Feature;

use App\Models\AttendanceRequest;
use App\Models\ZktecoAccessEvent;
use App\Models\ZktecoRawLog;
use App\Services\ZKTeco\ZktecoRawLogLifecycleService;
use App\Support\Zkteco\ZktecoDeviceSession;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ZKTecoIclockTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_SN = 'TEST-SN-001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_cdata_get_returns_registry_ok(): void
    {
        $response = $this->get('/iclock/cdata?SN='.self::DEVICE_SN.'&options=all&pushver=3.1.2');

        $response->assertOk();
        $response->assertSee('registry=ok');
        $response->assertSee('TimeZone=+06:00');
        $response->assertSee('SyncTime=3600');
        $response->assertHeader('Content-Length');
        $response->assertHeader('Connection', 'close');
        $response->assertHeader('Set-Cookie');
        $this->assertStringContainsString(
            'token='.ZktecoDeviceSession::computeToken(self::DEVICE_SN),
            (string) $response->headers->get('Set-Cookie')
        );
    }

    /**
     * Every table-upload ack must echo the session token. Without it SenseFace
     * rejects the ack, re-uploads the same rows forever and never polls
     * getrequest — the terminal goes silent right after one successful upload.
     */
    public function test_rtlog_upload_ack_echoes_the_session_token(): void
    {
        $body = "1\t2026-12-07 09:14:22\t7\t1\t15\t0\t0\t0\t0\t0\t0\t0\t0\t0\t0\t1234\n";

        $response = $this->call(
            'POST',
            '/iclock/cdata?SN='.self::DEVICE_SN.'&table=rtlog&count=1',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            $body
        );

        $response->assertOk();
        $this->assertSame('OK', trim($response->getContent()));
        $response->assertHeader('Set-Cookie');
        $this->assertStringContainsString(
            'token='.ZktecoDeviceSession::computeToken(self::DEVICE_SN),
            (string) $response->headers->get('Set-Cookie'),
            'The rtlog ack must echo the token cookie or the device re-uploads forever.'
        );
    }

    public function test_rtstate_upload_ack_echoes_the_session_token(): void
    {
        $response = $this->call(
            'POST',
            '/iclock/cdata?SN='.self::DEVICE_SN.'&table=rtstate&count=1',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            "1\t2026-12-07 09:14:22\t0\t1\t0\t0\t0\n"
        );

        $response->assertOk();
        $this->assertStringContainsString(
            'token=',
            (string) $response->headers->get('Set-Cookie')
        );
    }

    public function test_cdata_init_session_id_is_separate_from_registry_code(): void
    {
        $response = $this->get('/iclock/cdata?SN='.self::DEVICE_SN.'&options=all&PushOptionsFlag=1&pushver=3.1.2');

        $response->assertOk();
        $registryCode = ZktecoDeviceSession::registryCode(self::DEVICE_SN);
        $sessionId = ZktecoDeviceSession::sessionId(self::DEVICE_SN);
        $response->assertSee("RegistryCode={$registryCode}");
        $response->assertSee("SessionID={$sessionId}");
        $this->assertNotSame($registryCode, $sessionId);
    }

    public function test_compute_token_matches_protocol_formula(): void
    {
        $sn = self::DEVICE_SN;
        $expected = md5(
            ZktecoDeviceSession::registryCode($sn).$sn.ZktecoDeviceSession::sessionId($sn)
        );

        $this->assertSame($expected, ZktecoDeviceSession::computeToken($sn));
    }

    public function test_registry_sets_token_cookie_not_phpsessid(): void
    {
        $response = $this->post('/iclock/registry?SN='.self::DEVICE_SN, [], [
            'CONTENT_TYPE' => 'text/plain',
        ]);

        $response->assertOk();
        $registryCode = ZktecoDeviceSession::registryCode(self::DEVICE_SN);
        $response->assertSee("RegistryCode={$registryCode}");
        $setCookie = (string) $response->headers->get('Set-Cookie');
        $this->assertStringContainsString('token='.ZktecoDeviceSession::computeToken(self::DEVICE_SN), $setCookie);
        $this->assertStringNotContainsString('PHPSESSID', $setCookie);
    }

    public function test_transaction_tabledata_ack_uses_application_push_content_type_without_crlf(): void
    {
        $body = "transaction index=5315\tcardno=0\tpin=1189\tverified=15\tdoorid=1\teventtype=3\tinoutstate=0\ttime_second=850328170\n";
        $incomingToken = '284f70d2febbbed70281a60fd93d1dd8';

        $response = $this->call(
            'POST',
            '/iclock/cdata?SN='.self::DEVICE_SN.'&table=tabledata&tablename=transaction&count=1',
            [],
            ['token' => $incomingToken],
            [],
            [
                'CONTENT_TYPE' => 'application/push;charset=UTF-8',
                'HTTP_ACCEPT' => 'application/push',
            ],
            $body
        );

        $response->assertOk();
        $response->assertSee('transaction=1');
        $this->assertSame('transaction=1', $response->getContent());
        $response->assertHeader('Content-Type', 'application/push;charset=UTF-8');
        $response->assertHeader('Content-Length', '13');
        $response->assertHeader('Connection', 'close');
        $response->assertHeader('Set-Cookie');
        $this->assertStringContainsString('token='.$incomingToken, (string) $response->headers->get('Set-Cookie'));
    }

    public function test_transaction_tabledata_ack_is_device_safe_without_push_accept(): void
    {
        $body = "transaction index=5315\tcardno=0\tpin=1189\tverified=15\tdoorid=1\teventtype=3\tinoutstate=0\ttime_second=850328170\n";

        $response = $this->call(
            'POST',
            '/iclock/cdata?SN='.self::DEVICE_SN.'&table=tabledata&tablename=transaction&count=1',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            $body
        );

        $response->assertOk();
        $response->assertSee('transaction=1');
        $this->assertSame('transaction=1', $response->getContent());
        $response->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $response->assertHeader('Content-Length', '13');
        $response->assertHeader('Connection', 'close');
        $response->assertHeader('Set-Cookie');
    }

    public function test_ping_ack_has_no_trailing_crlf(): void
    {
        $response = $this->get('/iclock/ping?SN='.self::DEVICE_SN, [
            'HTTP_ACCEPT' => 'application/push',
        ]);

        $response->assertOk();
        $this->assertSame('OK', $response->getContent());
        $response->assertHeader('Content-Length', '2');

        $rawLog = ZktecoRawLog::query()->where('endpoint', '/iclock/ping')->latest('id')->first();
        $this->assertSame(ZktecoRawLogLifecycleService::TIER_HEARTBEAT, $rawLog?->log_tier);
        $this->assertNull($rawLog?->raw_body);
    }

    public function test_rtlog_upload_creates_access_events_and_attendance_request(): void
    {
        $body = "pin=1001\tverifytype=15\tevent=0\tinoutstatus=0\ttime=2026-06-16 08:30:00\teventaddr=1\n";

        $response = $this->call(
            'POST',
            '/iclock/cdata?SN='.self::DEVICE_SN.'&table=rtlog&count=1',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            $body
        );

        $response->assertOk();
        $response->assertSee('OK');
        $this->assertSame('OK', $response->getContent());

        $this->assertDatabaseHas('zkteco_raw_logs', ['device_sn' => self::DEVICE_SN]);
        $rawLog = ZktecoRawLog::query()->where('device_sn', self::DEVICE_SN)->latest('id')->first();
        $this->assertNotNull($rawLog?->processed_at);
        $this->assertNull($rawLog?->raw_body);
        $this->assertGreaterThan(0, ZktecoAccessEvent::query()->where('device_sn', self::DEVICE_SN)->count());
        $this->assertDatabaseHas('new_attendance_requests', [
            'employee_id' => 1001,
            'device_type' => 'zkteco',
        ]);

        $request = \App\Models\AttendanceRequest::query()->where('employee_id', 1001)->first();
        $this->assertNotNull($request?->requested_in_time);
        // Single punch of the day sets in only; out stays null until a later punch.
        $this->assertNull($request?->requested_out_time);
    }

    public function test_two_entry_punches_last_punch_wins_out(): void
    {
        $body = "pin=1002\tverifytype=15\tevent=0\tinoutstatus=0\ttime=2026-06-16 08:43:00\teventaddr=1\n"
            ."pin=1002\tverifytype=15\tevent=0\tinoutstatus=0\ttime=2026-06-16 08:56:00\teventaddr=1\n";

        $response = $this->call(
            'POST',
            '/iclock/cdata?SN='.self::DEVICE_SN.'&table=rtlog&count=2',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            $body
        );

        $response->assertOk();

        $request = AttendanceRequest::query()->where('employee_id', 1002)->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-06-16 08:43:00', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-06-16 08:56:00', $request->requested_out_time?->format('Y-m-d H:i:s'));
    }

    public function test_two_entry_punches_with_min_gap_set_out(): void
    {
        $body = "pin=1005\tverifytype=15\tevent=0\tinoutstatus=0\ttime=2026-06-16 08:59:00\teventaddr=1\n"
            ."pin=1005\tverifytype=15\tevent=0\tinoutstatus=0\ttime=2026-06-16 19:01:00\teventaddr=1\n";

        $response = $this->call(
            'POST',
            '/iclock/cdata?SN='.self::DEVICE_SN.'&table=rtlog&count=2',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            $body
        );

        $response->assertOk();

        $request = AttendanceRequest::query()->where('employee_id', 1005)->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-06-16 08:59:00', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-06-16 19:01:00', $request->requested_out_time?->format('Y-m-d H:i:s'));
    }

    public function test_entry_then_exit_with_gap_sets_out(): void
    {
        $body = "pin=1003\tverifytype=15\tevent=0\tinoutstatus=0\ttime=2026-06-16 08:30:00\teventaddr=1\n"
            ."pin=1003\tverifytype=15\tevent=0\tinoutstatus=1\ttime=2026-06-16 17:00:00\teventaddr=1\n";

        $response = $this->call(
            'POST',
            '/iclock/cdata?SN='.self::DEVICE_SN.'&table=rtlog&count=2',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            $body
        );

        $response->assertOk();

        $request = AttendanceRequest::query()->where('employee_id', 1003)->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-06-16 08:30:00', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-06-16 17:00:00', $request->requested_out_time?->format('Y-m-d H:i:s'));
    }

    public function test_na_second_punch_updates_out_last_punch_wins(): void
    {
        $body = "pin=1004\tverifytype=15\tevent=0\tinoutstatus=2\ttime=2026-06-16 08:43:00\teventaddr=1\n"
            ."pin=1004\tverifytype=15\tevent=0\tinoutstatus=2\ttime=2026-06-16 08:56:00\teventaddr=1\n";

        $response = $this->call(
            'POST',
            '/iclock/cdata?SN='.self::DEVICE_SN.'&table=rtlog&count=2',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            $body
        );

        $response->assertOk();

        $request = AttendanceRequest::query()->where('employee_id', 1004)->first();
        $this->assertNotNull($request);
        $this->assertSame('2026-06-16 08:43:00', $request->requested_in_time?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-06-16 08:56:00', $request->requested_out_time?->format('Y-m-d H:i:s'));
    }

    public function test_getrequest_endpoint_responds(): void
    {
        $response = $this->get('/iclock/getrequest?SN='.self::DEVICE_SN);

        $response->assertOk();
    }

    public function test_operator_can_retire_stuck_device_commands(): void
    {
        foreach (['getrequest', 'service_control'] as $channel) {
            \App\Models\ZktecoDeviceCommand::query()->create([
                'device_sn' => self::DEVICE_SN,
                'channel' => $channel,
                'command_template' => 'C:{CMDID}:DATA UPDATE user',
                'status' => 'pending',
            ]);
        }

        $this->artisan('zkteco:device-commands:purge', ['--device' => self::DEVICE_SN, '--dry-run' => true])
            ->expectsOutputToContain('would be retired')
            ->assertSuccessful();

        $this->assertSame(2, \App\Models\ZktecoDeviceCommand::query()
            ->where('device_sn', self::DEVICE_SN)
            ->where('status', 'pending')
            ->count(), 'A dry run must not retire anything');

        $this->artisan('zkteco:device-commands:purge', ['--device' => self::DEVICE_SN])
            ->assertSuccessful();

        $this->assertSame(0, \App\Models\ZktecoDeviceCommand::query()
            ->where('device_sn', self::DEVICE_SN)
            ->where('status', 'pending')
            ->count());

        $this->assertSame('[purged-by-operator]', \App\Models\ZktecoDeviceCommand::query()
            ->where('device_sn', self::DEVICE_SN)
            ->value('ack_payload'));
    }
}
