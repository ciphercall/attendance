<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Erp\ErpAuthBridge;
use Illuminate\Http\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AuthLoginBridgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_login_keeps_existing_fields_and_reports_bridge_disabled_by_default(): void
    {
        config(['erp.auth_bridge_enabled' => false]);

        $user = User::factory()->create([
            'email' => 'bridge-disabled@example.com',
            'password' => Hash::make('password123'),
        ]);

        $response = $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'password123',
        ]);

        $response->assertOk()
            ->assertJsonStructure([
                'success',
                'message',
                'token',
                'token_type',
                'expires_in',
                'user',
                'erp_auth' => ['bridged', 'status', 'message'],
            ])
            ->assertJsonPath('token_type', 'bearer')
            ->assertJsonPath('erp_auth.status', 'disabled')
            ->assertJsonPath('erp_auth.bridged', false);
    }

    public function test_api_login_reports_session_unavailable_and_never_exposes_erp_token(): void
    {
        config([
            'erp.auth_bridge_enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.auth_login_path' => '/api/v1/a/login',
            'erp.auth_timeout' => 10,
        ]);

        $user = User::factory()->create([
            'email' => 'bridge-success@example.com',
            'password' => Hash::make('password123'),
        ]);

        Http::fake([
            'http://erp.test/api/v1/a/login' => Http::response([
                'token' => 'erp-jwt-token-123',
                'token_type' => 'bearer',
                'expires_in' => 3600,
            ], 200),
        ]);

        $response = $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'password123',
        ]);

        $response->assertOk()
            ->assertJsonPath('erp_auth.status', 'session_unavailable')
            ->assertJsonPath('erp_auth.bridged', false)
            ->assertJsonMissingPath('erp_auth.token');
    }

    public function test_login_still_succeeds_when_erp_bridge_login_fails(): void
    {
        config([
            'erp.auth_bridge_enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.auth_login_path' => '/api/v1/a/login',
            'erp.auth_timeout' => 10,
        ]);

        $user = User::factory()->create([
            'email' => 'bridge-failed@example.com',
            'password' => Hash::make('password123'),
        ]);

        Http::fake([
            'http://erp.test/api/v1/a/login' => Http::response([
                'message' => 'Invalid ERP credentials',
            ], 401),
        ]);

        $response = $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'password123',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('token_type', 'bearer')
            ->assertJsonPath('erp_auth.status', 'failed')
            ->assertJsonPath('erp_auth.bridged', false)
            ->assertJsonPath('erp_auth.message', 'Invalid ERP credentials');
    }

    public function test_bridge_can_store_and_clear_token_in_server_session(): void
    {
        $request = Request::create('/fake', 'GET');
        $session = app('session')->driver();
        $session->start();
        $request->setLaravelSession($session);

        $bridge = app(ErpAuthBridge::class);
        $stored = $bridge->storeTokenInSession($request, ['token' => 'erp-web-session-token']);

        $this->assertTrue($stored);
        $this->assertSame('erp-web-session-token', $bridge->getTokenFromSession($request));

        $bridge->clearTokenFromSession($request);
        $this->assertNull($bridge->getTokenFromSession($request));
    }

    public function test_best_effort_logout_calls_erp_logout_endpoint_and_handles_failure(): void
    {
        config([
            'erp.auth_bridge_enabled' => true,
            'erp.base_url' => 'http://erp.test',
            'erp.auth_logout_path' => '/api/v1/logout',
            'erp.auth_timeout' => 10,
        ]);

        Http::fake([
            'http://erp.test/api/v1/logout' => Http::response(['message' => 'ok'], 500),
        ]);

        $result = app(ErpAuthBridge::class)->logoutWithToken('erp-session-token');

        $this->assertSame('failed', $result['status']);
        Http::assertSentCount(1);
    }
}

