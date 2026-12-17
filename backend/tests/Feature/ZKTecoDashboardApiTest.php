<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ZKTecoDashboardApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_stats_endpoint_is_public_without_jwt(): void
    {
        $this->getJson('/api/zkteco/stats')
            ->assertOk()
            ->assertJsonStructure([
                'devices',
                'users',
                'total_logs',
                'access_today',
                'endpoint_stats',
                'upload_stats',
            ]);
    }

    public function test_super_admin_can_fetch_zkteco_stats(): void
    {
        $user = User::factory()->create([
            'email' => 'dash@example.com',
            'password' => Hash::make('password'),
            'is_super_admin' => true,
        ]);

        $token = auth('api')->login($user);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/zkteco/stats');

        $response->assertOk()
            ->assertJsonStructure([
                'devices',
                'users',
                'total_logs',
                'access_today',
                'endpoint_stats',
                'upload_stats',
            ]);
    }
}
