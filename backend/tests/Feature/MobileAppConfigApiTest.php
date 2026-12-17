<?php

namespace Tests\Feature;

use App\Models\MobileAppEndpointConfig;
use App\Services\Reports\GoogleMapsKey;
use Database\Seeders\MobileAppEndpointConfigSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MobileAppConfigApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(MobileAppEndpointConfigSeeder::class);
    }

    public function test_app_config_endpoint_is_public_without_jwt(): void
    {
        $response = $this->getJson('/api/v1/mobile/app-config');

        $response->assertOk()
            ->assertJsonStructure([
                'version',
                'updated_at',
                'bases' => ['hrm', 'zkteco'],
                'endpoints' => [
                    'auth.login' => ['method', 'url', 'backend'],
                    'attendance.punch' => ['method', 'url', 'backend'],
                    'geo.upload' => ['method', 'url', 'backend'],
                ],
                'features',
            ])
            ->assertHeader('ETag')
            ->assertHeader('Cache-Control');
    }

    public function test_app_config_resolves_full_urls_from_bases(): void
    {
        MobileAppEndpointConfig::query()->where('key', 'base.hrm')->update([
            'path_or_value' => 'http://hrm.test',
        ]);
        MobileAppEndpointConfig::query()->where('key', 'base.zkteco')->update([
            'path_or_value' => 'http://zkteco.test',
        ]);

        $response = $this->getJson('/api/v1/mobile/app-config');

        $response->assertOk()
            ->assertJsonPath('bases.hrm', 'http://hrm.test')
            ->assertJsonPath('bases.zkteco', 'http://zkteco.test')
            ->assertJsonPath('endpoints.auth.login.url', 'http://hrm.test/api/v1/a/login')
            ->assertJsonPath('endpoints.attendance.punch.url', 'http://zkteco.test/api/v1/mobile/attendance-requests');
    }

    public function test_disabled_endpoints_are_excluded_from_public_config(): void
    {
        MobileAppEndpointConfig::query()
            ->where('key', 'payment.post')
            ->update(['enabled' => false]);

        $response = $this->getJson('/api/v1/mobile/app-config');

        $response->assertOk();
        $endpoints = $response->json('endpoints');
        $this->assertArrayNotHasKey('payment.post', $endpoints);
    }

    public function test_feature_flags_are_included(): void
    {
        $response = $this->getJson('/api/v1/mobile/app-config');

        $response->assertOk()
            ->assertJsonPath('features.sales.enabled', false)
            ->assertJsonPath('features.payment.enabled', false)
            ->assertJsonPath('features.geo.tracking.enabled', true)
            ->assertJsonPath('features.interval_minutes', 5);
    }

    public function test_etag_returns_304_when_unchanged(): void
    {
        $first = $this->getJson('/api/v1/mobile/app-config');
        $etag = $first->headers->get('ETag');

        $this->withHeader('If-None-Match', $etag)
            ->getJson('/api/v1/mobile/app-config')
            ->assertStatus(304);
    }

    public function test_google_maps_key_is_not_included_in_android_app_config(): void
    {
        MobileAppEndpointConfig::query()->updateOrCreate(
            ['key' => GoogleMapsKey::DB_KEY],
            [
                'category' => 'web',
                'label' => 'Google Maps API key',
                'path_or_value' => 'secret-web-maps-key',
                'enabled' => true,
                'sort_order' => 90,
            ],
        );

        $response = $this->getJson('/api/v1/mobile/app-config');

        $response->assertOk()
            ->assertDontSee('secret-web-maps-key', false);

        $this->assertArrayNotHasKey('web.google.maps_key', $response->json('endpoints') ?? []);
        $this->assertArrayNotHasKey('google', $response->json('bases') ?? []);
    }
}
