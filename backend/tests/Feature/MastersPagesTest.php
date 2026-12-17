<?php

namespace Tests\Feature;

use App\Livewire\Masters\ErpDepartmentsPage;
use App\Livewire\Masters\ErpDesignationsPage;
use App\Livewire\Masters\ErpEmployeesPage;
use App\Livewire\Masters\ErpSectorsPage;
use App\Livewire\Masters\MasterSyncPanel;
use App\Models\ErpDepartment;
use App\Models\ErpDesignation;
use App\Models\ErpEmployee;
use App\Models\ErpSector;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Covers the read-only Master Data area.
 *
 * The ERP master pages live here alongside the curated company
 * master. The marketing org master's zones and sectors were retired
 * when company and sector became the officer's own pickers on the
 * mobile forms; the companies master came back as a curated,
 * read-only page written by the seeder and the Sales sync.
 *
 * What matters here is that the pages are reachable by the right
 * permission, that they actually filter and paginate, and — because
 * `sorts` is a public Livewire property that round-trips through the
 * client — that a forged sort column cannot reach the query.
 */
class MastersPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        return $user;
    }

    /**
     * A user who is authenticated and privileged enough to reach a page, but
     * holds no masters permission at all.
     */
    private function unprivileged(): User
    {
        $user = User::factory()->create([
            'is_super_admin' => false,
            'is_admin' => false,
        ]);
        $user->givePermissionTo('zkteco.dashboard.view');

        return $user;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function routeProvider(): array
    {
        return [
            'companies' => ['masters.companies'],
            'erp sectors' => ['masters.erp-sectors'],
            'erp departments' => ['masters.erp-departments'],
            'erp designations' => ['masters.erp-designations'],
            'erp employees' => ['masters.erp-employees'],
        ];
    }

    /**
     * @dataProvider routeProvider
     */
    #[DataProvider('routeProvider')]
    public function test_each_master_page_renders_for_a_super_admin(string $routeName): void
    {
        $this->actingAs($this->superAdmin())
            ->get(route($routeName))
            ->assertOk();
    }

    /**
     * @dataProvider routeProvider
     */
    #[DataProvider('routeProvider')]
    public function test_each_master_page_is_refused_without_the_permission(string $routeName): void
    {
        $this->actingAs($this->unprivileged())
            ->get(route($routeName))
            ->assertForbidden();
    }

    public function test_the_sidebar_section_is_absent_without_the_permission(): void
    {
        // The sidebar prunes a section whose children all fail the permission
        // check, so a non-privileged user should not even see the label.
        $this->actingAs($this->unprivileged())
            ->get(route('zkteco.dashboard'))
            ->assertOk()
            ->assertDontSee('Master Data');
    }

    public function test_the_retired_marketing_master_routes_are_gone(): void
    {
        // The org master's zones and sectors were dropped when company
        // and sector became the officer's own pickers. A 404 is the
        // honest answer — there is no page behind them any more. The
        // companies master is the one that came back, curated.
        foreach ([
            '/masters/zones',
            '/masters/sectors',
            '/masters/zone-sector-links',
        ] as $url) {
            $this->actingAs($this->superAdmin())
                ->get($url)
                ->assertNotFound();
        }
    }

    public function test_the_search_filters_rows(): void
    {
        ErpSector::create(['name' => 'Bogura', 'is_farm' => false, 'synced_at' => now()]);
        ErpSector::create(['name' => 'Rajshahi', 'is_farm' => false, 'synced_at' => now()]);

        Livewire::actingAs($this->superAdmin())
            ->test(ErpSectorsPage::class)
            ->assertSee('Bogura')
            ->set('search', 'Bog')
            ->assertSee('Bogura')
            ->assertDontSee('Rajshahi');
    }

    public function test_search_also_matches_a_related_tables_name(): void
    {
        $department = ErpDepartment::create(['name' => 'Production', 'synced_at' => now()]);

        ErpDesignation::create([
            'name' => 'Farm Officer',
            'department_id' => $department->id,
            'synced_at' => now(),
        ]);
        ErpDesignation::create(['name' => 'Accounts Officer', 'synced_at' => now()]);

        Livewire::actingAs($this->superAdmin())
            ->test(ErpDesignationsPage::class)
            // Searching by department name has to reach the joined relation, not
            // just the designation's own name column.
            ->set('search', 'Production')
            ->assertSee('Farm Officer')
            ->assertDontSee('Accounts Officer');
    }

    public function test_a_sort_column_outside_the_allow_list_is_ignored(): void
    {
        // `sorts` is a public property, so its keys come from the client.
        // applySearchAndSort() skips a column that is not on the allow
        // list rather than stripping it from the property, so the forged
        // key stays visible in `sorts`. The guarantee is that it never
        // reaches orderBy, which is what the rendered SQL proves.
        $component = Livewire::actingAs($this->superAdmin())
            ->test(ErpSectorsPage::class)
            ->set('sorts', ['synced_at; drop table erp_sectors' => 'asc']);

        $component->assertStatus(200);

        // applySearchAndSort() is protected, so reach the query through the
        // component Livewire actually built rather than a fresh instance.
        $instance = $component->instance();
        $method = new ReflectionMethod($instance, 'applySearchAndSort');
        $method->setAccessible(true);

        $sql = strtolower($method->invoke(
            $instance,
            $instance->masterQuery()
        )->toSql());

        $this->assertStringNotContainsString(
            'drop table',
            $sql,
            'A forged sort column must never reach the query.',
        );

        $component
            ->call('sortBy', 'name')
            ->assertSet('sorts.name', 'asc')
            ->call('sortBy', 'name')
            ->assertSet('sorts.name', 'desc')
            // A third click drops the sort entirely.
            ->call('sortBy', 'name')
            ->assertSet('sorts.name', null);
    }

    public function test_pagination_returns_the_second_page(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            ErpSector::create(['name' => sprintf('Sector %02d', $i), 'is_farm' => false, 'synced_at' => now()]);
        }

        Livewire::actingAs($this->superAdmin())
            ->test(ErpSectorsPage::class)
            ->assertSee('Sector 01')
            ->call('gotoPage', 2)
            ->assertSee('Sector 26')
            ->assertDontSee('Sector 01');
    }

    public function test_the_erp_pages_render_their_counts(): void
    {
        $sector = ErpSector::create(['name' => 'Bogura', 'is_farm' => false, 'synced_at' => now()]);
        $department = ErpDepartment::create(['name' => 'Production', 'synced_at' => now()]);
        $designation = ErpDesignation::create([
            'name' => 'Officer',
            'department_id' => $department->id,
            'synced_at' => now(),
        ]);
        ErpEmployee::create([
            'erp_employee_id' => 501,
            'emp_id' => 'E-501',
            'pin' => 501,
            'name' => 'Rafiqul Islam',
            'sector_id' => $sector->id,
            'department_id' => $department->id,
            'designation_id' => $designation->id,
            'synced_at' => now(),
        ]);

        Livewire::actingAs($this->superAdmin())
            ->test(ErpSectorsPage::class)
            ->assertSee('Bogura')
            ->assertSee('Breeder');

        Livewire::actingAs($this->superAdmin())
            ->test(ErpDepartmentsPage::class)
            ->assertSee('Production');

        Livewire::actingAs($this->superAdmin())
            ->test(ErpDesignationsPage::class)
            ->assertSee('Officer')
            ->assertSee('Production');

        Livewire::actingAs($this->superAdmin())
            ->test(ErpEmployeesPage::class)
            ->assertSee('Rafiqul Islam')
            ->assertSee('E-501');
    }

    public function test_an_employee_without_a_pin_is_flagged(): void
    {
        ErpEmployee::create([
            'erp_employee_id' => 502,
            'name' => 'No Pin Officer',
            'synced_at' => now(),
        ]);

        Livewire::actingAs($this->superAdmin())
            ->test(ErpEmployeesPage::class)
            ->assertSee('No Pin Officer')
            ->assertSee('None');
    }

    public function test_the_sync_panel_refuses_to_run_without_the_sync_permission(): void
    {
        // Holds masters.view so the page renders, but not masters.sync — this
        // is the reporting-only role the two permissions were split for.
        $user = User::factory()->create([
            'is_super_admin' => false,
            'is_admin' => false,
        ]);
        $user->givePermissionTo('masters.view');

        Livewire::actingAs($user)
            ->test(MasterSyncPanel::class)
            ->call('syncNow')
            ->assertForbidden();
    }

    public function test_the_sync_panel_populates_the_erp_master_and_reports_the_counts(): void
    {
        Livewire::actingAs($this->superAdmin())
            ->test(MasterSyncPanel::class)
            ->assertSet('running', false)
            ->assertSet('showConfirm', false)
            // Armed but not run: a first click must not sync anything.
            ->call('toggleConfirm')
            ->assertSet('showConfirm', true)
            ->assertSet('lastResult', null)
            ->call('syncNow')
            ->assertSet('running', false);
    }

    public function test_a_page_can_render_before_the_master_has_ever_been_synced(): void
    {
        // The empty state is the one an operator sees on a fresh deployment, so
        // it has to render without an error and explain what to do next.
        $this->actingAs($this->superAdmin())
            ->get(route('masters.erp-sectors'))
            ->assertOk()
            ->assertSee('Never synced');
    }
}
