<?php

namespace Tests\Feature;

use App\Models\Marketing\MktCompany;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\Support\ClearsSeededCompanyMaster;
use Tests\TestCase;

/**
 * The profile-dropdown sync action.
 *
 * It is a POST form rather than a Livewire click because the topbar renders
 * outside the page's Livewire root, and it is gated on `masters.sync` so only a
 * privileged user can run it.
 *
 * Rendered-page assertions use `/reports`, not `/dashboard`: `/dashboard` is only
 * a redirect to `/zkteco/dashboard`, which uses `layouts/zkteco` — a different
 * layout with no topbar and therefore no dropdown to assert on.
 */
class MarketingSyncRouteTest extends TestCase
{
    use ClearsSeededCompanyMaster;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearSeededCompanyMaster();
    }

    private function fakeSalesCompanies(): void
    {
        Http::fake([
            'sales.ciphercall.dev/*' => Http::response([
                'data' => [
                    'companyList' => [['id' => 77, 'name' => 'Brand New Feeds Ltd.']],
                    'sectorList' => [],
                    'chicks' => ['companyList' => [], 'sectorList' => []],
                    'feed' => ['companyList' => []],
                ],
            ]),
        ]);
    }

    public function test_a_guest_cannot_reach_it(): void
    {
        $this->post(route('marketing.sync-companies'))->assertRedirect();
    }

    public function test_a_privileged_user_can_run_the_sync(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);

        MktCompany::query()->create(['name' => 'Kazi Farms Ltd.', 'source' => 'manual']);
        $this->fakeSalesCompanies();

        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $user->assignRole('Super Admin');

        $response = $this->actingAs($user)
            ->from('/reports')
            ->post(route('marketing.sync-companies'));

        $response->assertRedirect();
        $response->assertSessionHas('status');
        $this->assertTrue(
            MktCompany::query()->where('name', 'Brand New Feeds Ltd.')->exists(),
        );
    }

    public function test_a_user_without_the_sync_permission_is_refused(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);

        $user = User::factory()->create(['is_super_admin' => false, 'is_admin' => false]);

        $this->actingAs($user)
            ->post(route('marketing.sync-companies'))
            ->assertForbidden();
    }

    public function test_the_dropdown_item_is_hidden_without_the_permission(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);

        // Holds a real role and a real page permission, but NOT `masters.sync`.
        // Rendering is otherwise impossible — `/reports` would 403 and there
        // would be no dropdown left to assert on.
        $role = Role::query()->firstOrCreate([
            'name' => 'Reporting Only',
            'guard_name' => 'web',
        ]);
        $role->syncPermissions(['reports.hub.view']);

        $user = User::factory()->create(['is_super_admin' => false, 'is_admin' => false]);
        $user->assignRole($role);

        $html = $this->actingAs($user)->get('/reports')->assertOk()->getContent();

        $this->assertStringNotContainsString('Sync companies', $html);
    }

    public function test_the_dropdown_item_is_shown_to_a_privileged_user(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);

        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $user->assignRole('Super Admin');

        $html = $this->actingAs($user)->get('/reports')->assertOk()->getContent();

        $this->assertStringContainsString('Sync companies', $html);
        $this->assertStringContainsString(route('marketing.sync-companies'), $html);
    }
}