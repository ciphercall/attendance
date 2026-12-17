<?php

namespace Tests\Feature;

use App\Livewire\Masters\MarketingCompaniesPage;
use App\Models\Marketing\MktCompany;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\Support\ClearsSeededCompanyMaster;
use Tests\TestCase;

/**
 * Covers the curated company master page.
 *
 * The page is a read-only view over `mkt_companies` — the seeder
 * writes the curated rows and `marketing:sync-companies` only ever
 * adds Sales rows whose names are not held locally. What matters
 * here is that the page is permission-gated, that the search
 * reaches both the name and the brand, that the source and status
 * chips a supervisor reads are honest, and — because `sorts` is a
 * public Livewire property — that a forged sort column cannot
 * reach the query.
 *
 * Each test clears the table first: the master is seeded by a migration,
 * so `RefreshDatabase` leaves all 93 curated rows present. These tests
 * assert on rows they create themselves (pagination boundaries, an empty
 * state, a specific search result), so they have to state their own
 * fixture rather than inherit the shipped one.
 */
class MarketingCompaniesPageTest extends TestCase
{
    use ClearsSeededCompanyMaster;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->clearSeededCompanyMaster();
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

    private function unprivileged(): User
    {
        $user = User::factory()->create([
            'is_super_admin' => false,
            'is_admin' => false,
        ]);
        $user->givePermissionTo('zkteco.dashboard.view');

        return $user;
    }

    public function test_the_page_renders_for_a_super_admin(): void
    {
        $this->actingAs($this->superAdmin())
            ->get(route('masters.companies'))
            ->assertOk()
            ->assertSee('Companies')
            ->assertSee('Curated');
    }

    public function test_the_page_is_refused_without_the_permission(): void
    {
        $this->actingAs($this->unprivileged())
            ->get(route('masters.companies'))
            ->assertForbidden();
    }

    public function test_the_curated_master_renders_with_its_chips(): void
    {
        MktCompany::create([
            'name' => 'Kazi Farms Ltd.',
            'source' => 'manual',
            'source_id' => 1,
            'brand' => 'Kazi Farms Group / Kazi Feed',
            'category' => 'both',
            'feed' => true,
            'chicks' => true,
            'breeder' => true,
            'notes' => 'Feed and day-old chicks publicly identified',
        ]);

        Livewire::actingAs($this->superAdmin())
            ->test(MarketingCompaniesPage::class)
            ->assertSee('Kazi Farms Ltd.')
            ->assertSee('Kazi Farms Group / Kazi Feed')
            ->assertSee('Both')
            ->assertSee('Curated')
            ->assertSee('Active')
            ->assertSee('Feed and day-old chicks publicly identified');
    }

    public function test_a_sales_row_and_a_retired_row_are_labeled(): void
    {
        MktCompany::create([
            'name' => 'Upstream Feeds Ltd.',
            'source' => 'sales',
            'source_id' => 9001,
            'category' => 'feed',
            'feed' => true,
            'chicks' => false,
            'breeder' => false,
            'synced_at' => now(),
        ]);
        MktCompany::create([
            'name' => 'Retired Mills Ltd.',
            'source' => 'manual',
            'source_id' => 91,
            'category' => 'feed',
            'feed' => true,
            'chicks' => false,
            'breeder' => false,
            'is_active' => false,
        ]);

        Livewire::actingAs($this->superAdmin())
            ->test(MarketingCompaniesPage::class)
            ->assertSee('Upstream Feeds Ltd.')
            ->assertSee('Sales')
            ->assertSee('Retired Mills Ltd.')
            ->assertSee('Inactive');
    }

    public function test_an_unknown_capability_is_shown_as_unknown(): void
    {
        // SL 13 Padma records breeder = "Unknown". The page must not
        // render it as a flat "no" — that would assert the company
        // does not breed, which the source research never said.
        MktCompany::create([
            'name' => 'Padma Feed & Chicks Ltd.',
            'source' => 'manual',
            'source_id' => 13,
            'category' => 'both',
            'feed' => true,
            'chicks' => true,
            'breeder' => null,
        ]);

        Livewire::actingAs($this->superAdmin())
            ->test(MarketingCompaniesPage::class)
            ->assertSee('Breeder ?');
    }

    public function test_the_search_reaches_the_name_and_the_brand(): void
    {
        MktCompany::create([
            'name' => 'Kazi Farms Ltd.',
            'source' => 'manual',
            'source_id' => 1,
            'brand' => 'Kazi Farms Group',
            'category' => 'both',
            'feed' => true,
            'chicks' => true,
        ]);
        MktCompany::create([
            'name' => 'Nourish Poultry & Hatchery Ltd.',
            'source' => 'manual',
            'source_id' => 2,
            'brand' => 'Nourish',
            'category' => 'both',
            'feed' => true,
            'chicks' => true,
        ]);

        Livewire::actingAs($this->superAdmin())
            ->test(MarketingCompaniesPage::class)
            ->assertSee('Kazi Farms Ltd.')
            ->assertSee('Nourish Poultry & Hatchery Ltd.')
            ->set('search', 'Nourish')
            ->assertSee('Nourish Poultry & Hatchery Ltd.')
            ->assertDontSee('Kazi Farms Ltd.')
            ->set('search', 'Kazi Farms Group')
            ->assertSee('Kazi Farms Ltd.')
            ->assertDontSee('Nourish Poultry & Hatchery Ltd.');
    }

    public function test_a_sort_column_outside_the_allow_list_is_ignored(): void
    {
        // `sorts` is a public property, so its keys arrive from the client.
        // applySearchAndSort() skips any column that is not on the allow
        // list rather than stripping it from the property, so the forged
        // key stays visible in `sorts` — the guarantee is that it never
        // reaches orderBy, which is what the rendered SQL proves.
        $component = Livewire::actingAs($this->superAdmin())
            ->test(MarketingCompaniesPage::class)
            ->set('sorts', ['name; drop table mkt_companies' => 'asc']);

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
            ->call('sortBy', 'category')
            ->assertSet('sorts.category', 'asc')
            ->call('sortBy', 'category')
            ->assertSet('sorts.category', 'desc')
            // A third click drops the sort entirely.
            ->call('sortBy', 'category')
            ->assertSet('sorts.category', null);
    }

    public function test_pagination_returns_the_second_page(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            MktCompany::create([
                'name' => sprintf('Company %02d Ltd.', $i),
                'source' => 'manual',
                'source_id' => $i,
                'category' => 'feed',
                'feed' => true,
                'chicks' => false,
                'breeder' => false,
            ]);
        }

        Livewire::actingAs($this->superAdmin())
            ->test(MarketingCompaniesPage::class)
            ->assertSee('Company 01 Ltd.')
            ->call('gotoPage', 2)
            ->assertSee('Company 26 Ltd.')
            ->assertDontSee('Company 01 Ltd.');
    }

    public function test_the_empty_state_renders_before_any_company_exists(): void
    {
        Livewire::actingAs($this->superAdmin())
            ->test(MarketingCompaniesPage::class)
            ->assertSee('No companies match');
    }

    /**
     * Regression: the Category column once used `@match` with component
     * tags in its arms.
     *
     * `@match` requires each arm to be a PHP expression, and a component tag
     * is not one. Blade cannot extract the arms, so it compiled the whole
     * directive as literal text and the cell rendered `@match
     * ($row->category)` plus a stray `</td>` beside the chip markup — the
     * page looked broken in a browser while every other assertion still
     * passed, because the chips themselves were in the HTML too.
     *
     * Asserting the labels were present could not catch that. These assert
     * the directive text is absent.
     */
    public function test_the_category_cell_renders_a_chip_and_leaks_no_blade_directive(): void
    {
        foreach ([
            ['Both Probe Ltd.', 'both'],
            ['Feed Probe Ltd.', 'feed'],
            ['Chicks Probe Ltd.', 'chicks'],
            ['Uncategorised Probe Ltd.', null],
        ] as [$name, $category]) {
            MktCompany::create([
                'name' => $name,
                'source' => 'manual',
                'category' => $category,
            ]);
        }

        $html = (string) Livewire::actingAs($this->superAdmin())
            ->test(MarketingCompaniesPage::class)
            ->html();

        // Match on the directive as it would actually leak — an opening
        // `@match (` with its terminating `@endmatch` — rather than the bare
        // word, which appears in the view's own explanatory comment.
        $this->assertStringNotContainsString('@match (', $html);
        $this->assertStringNotContainsString('@endmatch', $html);
        // The raw arm source showing up is the same failure, one layer down.
        $this->assertStringNotContainsString("'both' =>", $html);
        $this->assertStringNotContainsString('</x-zkteco.status-chip>,', $html);

        // Each branch still renders its chip rather than nothing at all.
        foreach (['Both', 'Feed', 'Chicks'] as $label) {
            $this->assertStringContainsString(">{$label}<", $html);
        }

        // A leaked directive closed the cell early, so the tag counts drift.
        $this->assertSame(
            substr_count($html, '<td'),
            substr_count($html, '</td>'),
            'Table cells must stay balanced — a leaked Blade directive closes a cell early.',
        );
    }
}
