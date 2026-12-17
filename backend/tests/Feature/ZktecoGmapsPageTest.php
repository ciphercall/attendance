<?php

namespace Tests\Feature;

use App\Livewire\Reports\GeoTrackingReportPage;
use App\Models\MobileAppEndpointConfig;
use App\Models\User;
use App\Services\Reports\GoogleMapsKey;
use Database\Seeders\MobileAppEndpointConfigSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ZktecoGmapsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['services.google.maps_key' => '']);
    }

    public function test_guest_get_to_gmaps_page_redirects_to_login(): void
    {
        $this->get('/zkteco-gmaps.php')->assertRedirect('/login');
    }

    public function test_guest_post_to_gmaps_page_redirects_to_login(): void
    {
        $this->post('/zkteco-gmaps.php', [
            'maps_key' => 'guest-must-not-save',
        ])->assertRedirect('/login');

        $this->assertNull(
            MobileAppEndpointConfig::query()->where('key', GoogleMapsKey::DB_KEY)->value('path_or_value')
        );
    }

    public function test_viewer_without_edit_cannot_open_gmaps_page(): void
    {
        $user = User::factory()->create();
        $role = Role::query()->create(['name' => 'Gmaps Key Viewer', 'guard_name' => 'web']);
        $role->givePermissionTo('settings.mobile_app.view');
        $user->assignRole($role);

        $this->actingAs($user)
            ->get('/zkteco-gmaps.php')
            ->assertForbidden();
    }

    public function test_super_admin_get_shows_form_and_geo_link(): void
    {
        $user = $this->superAdmin();

        $this->actingAs($user)
            ->get('/zkteco-gmaps.php')
            ->assertOk()
            ->assertSee('Google Maps API key')
            ->assertSee('/reports/geo-tracking')
            ->assertSee('No Maps key is saved yet')
            ->assertDontSee('500 | Server Error', false);
    }

    public function test_super_admin_post_stores_database_row(): void
    {
        $user = $this->superAdmin();

        $this->actingAs($user)
            ->from('/zkteco-gmaps.php')
            ->post('/zkteco-gmaps.php', [
                'maps_key' => 'phpunit-gmaps-key',
            ])
            ->assertRedirect('/zkteco-ks.php')
            ->assertSessionHas('status');

        $this->assertSame(
            'phpunit-gmaps-key',
            MobileAppEndpointConfig::query()->where('key', GoogleMapsKey::DB_KEY)->value('path_or_value')
        );

        $this->actingAs($user)
            ->get('/zkteco-gmaps.php')
            ->assertOk()
            ->assertSee('A Maps key is already saved')
            ->assertDontSee('phpunit-gmaps-key');
    }

    public function test_gmaps_post_is_on_geo_page_not_android_config(): void
    {
        $this->seed(MobileAppEndpointConfigSeeder::class);
        $user = $this->superAdmin();

        $this->actingAs($user)
            ->post('/zkteco-gmaps.php', [
                'maps_key' => 'gmaps-page-key',
            ])
            ->assertRedirect('/zkteco-ks.php');

        $this->assertSame(
            'gmaps-page-key',
            app(GoogleMapsKey::class)->get()
        );

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->assertSee('gmaps-page-key');

        $this->getJson('/api/v1/mobile/app-config')
            ->assertOk()
            ->assertDontSee('gmaps-page-key', false);
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole(Role::findByName('Super Admin', 'web'));

        return $user;
    }
}
