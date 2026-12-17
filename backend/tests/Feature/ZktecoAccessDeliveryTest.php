<?php

namespace Tests\Feature;

use App\Models\ZktecoAccessEvent;
use App\Models\ZktecoRawLog;
use App\Services\AttendanceRequestWorkflowService;
use App\Support\Zkteco\ZktecoDeviceSession;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A failed ingest must never become a 5xx.
 *
 * The terminal treats any failed ack as "re-send", so a 500 wedges it into
 * replaying the same batch forever. These pin that behaviour — and pin the one
 * contract that must survive it: a tabledata reply we could not parse still
 * returns ERROR so the device re-sends.
 */
class ZktecoAccessDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_SN = 'TEST-SN-001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_an_rtlog_upload_still_acks_when_attendance_writing_fails(): void
    {
        // The device is mid-delivery; a row that cannot be projected into an
        // attendance request must not stop the other events being stored.
        $this->app->instance(AttendanceRequestWorkflowService::class, new class
        {
            public function recordFromAccessEvent(ZktecoAccessEvent $event): void
            {
                throw new \RuntimeException('projection failed');
            }
        });

        $response = $this->postRtlog("pin=1234\tverifytype=15\tevent=0\tinoutstatus=0\ttime=2026-12-07 09:14:22\teventaddr=1\n");

        $response->assertOk();
        $this->assertSame('OK', trim($response->getContent()));
        $response->assertHeader('Set-Cookie');

        // The event itself is retained, so the day row is replayable.
        $this->assertSame(1, ZktecoAccessEvent::query()->count());
    }

    public function test_the_same_batch_is_acked_even_when_every_event_fails(): void
    {
        $this->app->instance(AttendanceRequestWorkflowService::class, new class
        {
            public function recordFromAccessEvent(ZktecoAccessEvent $event): void
            {
                throw new \RuntimeException('projection failed');
            }
        });

        $body = "pin=1234\tverifytype=15\tevent=0\tinoutstatus=0\ttime=2026-12-07 09:14:22\teventaddr=1\n"
            ."pin=5678\tverifytype=15\tevent=0\tinoutstatus=0\ttime=2026-12-07 09:15:02\teventaddr=1\n";

        $response = $this->postRtlog($body);

        $response->assertOk();
        $this->assertSame('OK', trim($response->getContent()));
        $this->assertSame(2, ZktecoAccessEvent::query()->count());
    }

    public function test_an_unparseable_tabledata_reply_still_asks_the_device_to_resend(): void
    {
        // The guard must not turn a genuine parse failure into a silent success:
        // ERROR is what makes the device send the batch again.
        $response = $this->call(
            'POST',
            '/iclock/cdata?SN='.self::DEVICE_SN.'&table=tabledata&tablename=user&count=1',
            [], [], [],
            ['CONTENT_TYPE' => 'text/plain'],
            "garbage that parses to nothing\n"
        );

        $response->assertOk();
        $this->assertSame('ERROR', trim($response->getContent()));
    }

    public function test_a_biometric_upload_that_stores_nothing_is_not_errored_into_a_loop(): void
    {
        // A biometric dump parses deterministically, so ERROR -> re-send can
        // never succeed; it just blocks attendance behind it forever.
        $response = $this->call(
            'POST',
            '/iclock/cdata?SN='.self::DEVICE_SN.'&table=tabledata&tablename=biodata&count=1',
            [], [], [],
            ['CONTENT_TYPE' => 'text/plain'],
            "biodata\tpin=2344\tno=6\tvalid=1\ttmp=\n"
        );

        $response->assertOk();
        $this->assertNotSame('ERROR', trim($response->getContent()));
        $this->assertSame('biodata=1', trim($response->getContent()));
    }

    public function test_a_userpic_upload_is_acknowledged_instead_of_looping(): void
    {
        // A profile JPEG is not an enrolment image, so nothing is stored — but it
        // must not answer ERROR: the body is deterministic, so a re-send would
        // loop the same 62 KB photo forever and block the punches behind it.
        $response = $this->call(
            'POST',
            '/iclock/cdata?SN='.self::DEVICE_SN.'&table=tabledata&tablename=userpic&count=1',
            [], [], [],
            ['CONTENT_TYPE' => 'text/plain'],
            "userpic\tpin=2344\tfilename=2344.jpg\tsize=62308\tcontent=/9j/6QAEAD/2wBDAA"
        );

        $response->assertOk();
        $this->assertNotSame('ERROR', trim($response->getContent()));
        $this->assertSame('userpic=1', trim($response->getContent()));

        // Handled uploads are marked processed, so they stop reading as "no rows".
        $this->assertNotNull(
            ZktecoRawLog::query()->where('endpoint', '/iclock/cdata')->latest('id')->first()?->processed_at
        );
        $this->assertDatabaseMissing('device_user_templates', [
            'employee_id' => 2344,
            'credential_type' => 'face',
        ]);
    }

    public function test_a_userpic_without_an_image_is_not_claimed_as_handled(): void
    {
        $response = $this->call(
            'POST',
            '/iclock/cdata?SN='.self::DEVICE_SN.'&table=tabledata&tablename=userpic&count=1',
            [], [], [],
            ['CONTENT_TYPE' => 'text/plain'],
            "userpic\tpin=2344\tfilename=2344.jpg"
        );

        $response->assertOk();
        $this->assertNotSame('ERROR', trim($response->getContent()));
        $this->assertNull(
            ZktecoRawLog::query()->where('endpoint', '/iclock/cdata')->latest('id')->first()?->processed_at
        );
    }

    public function test_a_parseable_biodata_upload_acks_its_count_and_stores_the_template(): void
    {
        // The counterpart of the no-loop case: when the ADMS fields do parse,
        // the ack must echo the count and the template must exist — otherwise
        // "non-blocking" could hide a silent drop.
        $response = $this->call(
            'POST',
            '/iclock/cdata?SN='.self::DEVICE_SN.'&table=tabledata&tablename=biodata&count=1',
            [], [], [],
            ['CONTENT_TYPE' => 'text/plain'],
            "biodata\tpin=2344\tno=6\tindex=0\tvalid=1\ttmp=FINGER-TEMPLATE\n"
        );

        $response->assertOk();
        $this->assertSame('biodata=1', trim($response->getContent()));
        $this->assertDatabaseHas('device_user_templates', [
            'employee_id' => 2344,
            'vendor' => 'zkteco',
            'credential_type' => 'fingerprint',
            'finger_id' => 6,
            'template' => 'FINGER-TEMPLATE',
        ]);
    }

    public function test_the_querydata_fallthrough_echoes_the_token_cookie(): void
    {
        $response = $this->call(
            'POST',
            '/iclock/querydata?SN='.self::DEVICE_SN.'&type=options',
            [], [], [],
            ['CONTENT_TYPE' => 'text/plain'],
            'options=all'
        );

        $response->assertOk();
        $this->assertSame('OK', trim($response->getContent()));
        $this->assertStringContainsString(
            'token='.ZktecoDeviceSession::computeToken(self::DEVICE_SN),
            (string) $response->headers->get('Set-Cookie'),
            'A bare OK here makes SenseFace reject the ack and re-upload.'
        );
    }

    public function test_fdata_echoes_the_token_cookie(): void
    {
        $response = $this->call(
            'POST',
            '/iclock/fdata?SN='.self::DEVICE_SN,
            [], [], [],
            ['CONTENT_TYPE' => 'application/octet-stream'],
            'binary'
        );

        $response->assertOk();
        $this->assertSame('OK', trim($response->getContent()));
        $this->assertStringContainsString(
            'token='.ZktecoDeviceSession::computeToken(self::DEVICE_SN),
            (string) $response->headers->get('Set-Cookie')
        );
    }

    private function postRtlog(string $body): TestResponse
    {
        return $this->call(
            'POST',
            '/iclock/cdata?SN='.self::DEVICE_SN.'&table=rtlog&count=1',
            [], [], [],
            ['CONTENT_TYPE' => 'text/plain'],
            $body
        );
    }
}
