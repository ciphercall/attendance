<?php

namespace Tests\Feature;

use App\Livewire\Reports\GeoTrackingReportPage;
use App\Livewire\Settings\MobileAppEndpointSettingsPage;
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

class ZktecoMapsKeyPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['services.google.maps_key' => '']);
    }

    public function test_guest_get_to_maps_key_page_redirects_to_login(): void
    {
        $this->get('/zkteco-maps-key.php')->assertRedirect(route('login'));
    }

    public function test_guest_post_to_maps_key_page_redirects_to_login(): void
    {
        $this->post('/zkteco-maps-key.php', [
            'maps_key' => 'guest-must-not-save',
        ])->assertRedirect(route('login'));

        $this->assertNull(
            MobileAppEndpointConfig::query()->where('key', GoogleMapsKey::DB_KEY)->value('path_or_value')
        );
    }

    public function test_viewer_without_edit_cannot_open_maps_key_page(): void
    {
        $user = User::factory()->create();
        $role = Role::query()->create(['name' => 'Maps Key Viewer', 'guard_name' => 'web']);
        $role->givePermissionTo('settings.mobile_app.view');
        $user->assignRole($role);

        $this->actingAs($user)
            ->get('/zkteco-maps-key.php')
            ->assertForbidden();
    }

    public function test_super_admin_get_shows_form_and_geo_link(): void
    {
        $user = $this->superAdmin();

        $this->actingAs($user)
            ->get('/zkteco-maps-key.php')
            ->assertOk()
            ->assertSee('Google Maps API key')
            ->assertSee('/reports/geo-tracking')
            ->assertSee('No Maps key is saved yet');
    }

    public function test_super_admin_post_stores_database_row(): void
    {
        $user = $this->superAdmin();

        $this->actingAs($user)
            ->from('/zkteco-maps-key.php')
            ->post('/zkteco-maps-key.php', [
                'maps_key' => 'phpunit-maps-key',
            ])
            ->assertRedirect('/zkteco-maps-key.php')
            ->assertSessionHas('status');

        $this->assertSame(
            'phpunit-maps-key',
            MobileAppEndpointConfig::query()->where('key', GoogleMapsKey::DB_KEY)->value('path_or_value')
        );

        $this->actingAs($user)
            ->get('/zkteco-maps-key.php')
            ->assertOk()
            ->assertSee('A Maps key is already saved')
            ->assertDontSee('phpunit-maps-key');
    }

    public function test_maps_key_post_is_on_geo_page_not_android_config(): void
    {
        $this->seed(MobileAppEndpointConfigSeeder::class);
        $user = $this->superAdmin();

        $this->actingAs($user)
            ->post('/zkteco-maps-key.php', [
                'maps_key' => 'settings-maps-key',
            ])
            ->assertRedirect('/zkteco-maps-key.php');

        $this->assertSame(
            'settings-maps-key',
            app(GoogleMapsKey::class)->get()
        );

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->assertSee('settings-maps-key');

        $this->getJson('/api/v1/mobile/app-config')
            ->assertOk()
            ->assertDontSee('settings-maps-key', false);
    }

    public function test_settings_page_links_to_maps_key_page_without_livewire_key_field(): void
    {
        $this->seed(MobileAppEndpointConfigSeeder::class);
        $user = $this->superAdmin();

        $this->actingAs($user)
            ->get(route('settings.mobile-app-api'))
            ->assertOk()
            ->assertSee('/zkteco-maps-key.php')
            ->assertDontSee('wire:model.defer="googleMapsKey"', false);

        Livewire::actingAs($user)
            ->test(MobileAppEndpointSettingsPage::class)
            ->assertOk()
            ->assertSee('/zkteco-maps-key.php');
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
