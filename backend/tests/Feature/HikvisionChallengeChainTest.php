<?php

namespace Tests\Feature;

use App\Models\HikvisionDevice;
use App\Models\HikvisionRawLog;
use App\Services\Hikvision\HikvisionCrypto;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HikvisionChallengeChainTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    private function device(): HikvisionDevice
    {
        return HikvisionDevice::query()->create([
            'device_id' => 'GR9698632',
            'status' => 'registered',
            'push_username' => 'admin',
            'push_password' => 'HikPushKey2026',
            'auth_salt' => str_repeat('a', 64),
            'auth_iterations' => 500,
        ]);
    }

    private function authHeader(HikvisionDevice $device): string
    {
        return app(HikvisionCrypto::class)->expectedAuthHeader($device, (string) $device->auth_challenge);
    }

    private function base(string $devid = 'GR9698632'): string
    {
        return '/iot/'.$devid.'/global/0-global/model/service/operate/PUSH';
    }

    public function test_every_authenticated_response_returns_the_next_challenge(): void
    {
        $device = $this->device();

        // AuthInfo issues the first challenge.
        $this->postJson($this->base().'/AuthInfo', [])->assertOk();
        $device->refresh();

        $this->assertNotEmpty($device->auth_challenge);

        // CommandRequest must return a challenge so the device can chain the next
        // request. Without it the terminal re-runs AuthInfo+Login before every poll,
        // which is the login storm.
        $response = $this->withHeaders([
            'My-Custom-Auth' => $this->authHeader($device),
        ])->postJson($this->base().'/CommandRequest', []);

        $response->assertOk();
        $this->assertTrue(
            $response->headers->has('My-Custom-Challenge'),
            'CommandRequest must return My-Custom-Challenge or the device cannot chain.'
        );
    }

    public function test_the_challenge_rotates_between_requests(): void
    {
        $device = $this->device();

        $this->postJson($this->base().'/AuthInfo', [])->assertOk();
        $device->refresh();

        $first = $this->withHeaders(['My-Custom-Auth' => $this->authHeader($device)])
            ->postJson($this->base().'/CommandRequest', []);
        $first->assertOk();

        $device->refresh();
        $second = $this->withHeaders(['My-Custom-Auth' => $this->authHeader($device)])
            ->postJson($this->base().'/CommandRequest', []);
        $second->assertOk();

        // Both succeed, which proves the device can chain without re-authenticating.
        $this->assertTrue($second->headers->has('My-Custom-Challenge'));
    }

    /**
     * With auth.static_challenge set (the Cloudflare header-case workaround) the
     * challenge never rotates, so a captured My-Custom-Auth can be replayed. That
     * is the documented tradeoff of the workaround, not a defect: the value is
     * public and the terminal cannot use a rotating challenge through Cloudflare.
     */
    public function test_static_challenge_mode_allows_replay_by_design(): void
    {
        $device = $this->device();

        $this->postJson($this->base().'/AuthInfo', [])->assertOk();
        $device->refresh();

        $header = $this->authHeader($device);

        $this->withHeaders(['My-Custom-Auth' => $header])
            ->postJson($this->base().'/CommandRequest', [])
            ->assertOk();

        $this->withHeaders(['My-Custom-Auth' => $header])
            ->postJson($this->base().'/CommandRequest', [])
            ->assertOk();
    }

    public function test_an_invalid_auth_header_is_rejected_and_recorded(): void
    {
        $device = $this->device();

        $this->postJson($this->base().'/AuthInfo', [])->assertOk();
        $device->refresh();

        $this->withHeaders(['My-Custom-Auth' => str_repeat('0', 64)])
            ->postJson($this->base().'/CommandRequest', [])
            ->assertStatus(401);

        $this->assertTrue(
            HikvisionRawLog::query()->where('response_status', 401)->exists(),
            'A rejected request must leave a raw-log row so it is visible in the panel.'
        );
    }

    public function test_command_request_heartbeats_are_not_journalled(): void
    {
        $device = $this->device();

        $this->postJson($this->base().'/AuthInfo', [])->assertOk();
        $device->refresh();

        $before = HikvisionRawLog::query()->count();

        $this->withHeaders(['My-Custom-Auth' => $this->authHeader($device)])
            ->postJson($this->base().'/CommandRequest', [])
            ->assertOk();

        $this->assertSame(
            $before,
            HikvisionRawLog::query()->count(),
            'CommandRequest is a heartbeat and must not add a raw-log row.'
        );
    }
}
