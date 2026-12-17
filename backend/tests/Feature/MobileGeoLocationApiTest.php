<?php

namespace Tests\Feature;

use App\Models\MobileFcmToken;
use App\Models\MobileLocationPing;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MobileGeoLocationApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_store_geo_location_ping(): void
    {
        $response = $this->postJson('/api/v1/mobile/geo-location', [
            'employee_id' => 42,
            'lat' => 23.8103,
            'lng' => 90.4125,
            'address' => 'Dhaka, Bangladesh',
            'accuracy_m' => 12.5,
            'source' => 'background',
            'device_id' => 'android-test-1',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('ping.employeeId', 42)
            ->assertJsonPath('ping.lat', 23.8103);

        $this->assertDatabaseHas('mobile_location_pings', [
            'employee_id' => 42,
            'source' => 'background',
        ]);
    }

    public function test_list_geo_location_history_for_employee(): void
    {
        MobileLocationPing::query()->create([
            'employee_id' => 7,
            'lat' => 23.0,
            'lng' => 90.0,
            'captured_at' => now()->subHour(),
            'source' => 'manual',
        ]);

        $response = $this->getJson('/api/v1/mobile/geo-location?employee_id=7');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'records');
    }

    public function test_register_fcm_token(): void
    {
        $response = $this->postJson('/api/v1/mobile/fcm-token', [
            'employee_id' => 99,
            'fcm_token' => 'test-fcm-token-abc',
            'device_id' => 'device-99',
            'geo_tracking_enabled' => true,
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('mobile_fcm_tokens', [
            'employee_id' => 99,
            'fcm_token' => 'test-fcm-token-abc',
            'geo_tracking_enabled' => true,
        ]);
    }

    public function test_fcm_token_upsert_updates_existing_row(): void
    {
        MobileFcmToken::query()->create([
            'employee_id' => 5,
            'fcm_token' => 'same-token',
            'geo_tracking_enabled' => false,
        ]);

        $this->postJson('/api/v1/mobile/fcm-token', [
            'employee_id' => 5,
            'fcm_token' => 'same-token',
            'geo_tracking_enabled' => true,
        ])->assertCreated();

        $this->assertDatabaseCount('mobile_fcm_tokens', 1);
        $this->assertDatabaseHas('mobile_fcm_tokens', [
            'employee_id' => 5,
            'geo_tracking_enabled' => true,
        ]);
    }

    public function test_geo_fcm_wake_pretend_counts_enabled_tokens(): void
    {
        MobileFcmToken::query()->create([
            'employee_id' => 3,
            'fcm_token' => 'wake-token',
            'geo_tracking_enabled' => true,
        ]);

        $this->artisan('zkteco:geo-fcm-wake', ['--pretend' => true])
            ->expectsOutputToContain('sent=1')
            ->assertSuccessful();
    }
}
