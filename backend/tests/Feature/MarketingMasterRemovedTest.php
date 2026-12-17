<?php

namespace Tests\Feature;

use App\Models\Marketing\MktMarket;
use App\Models\Marketing\MktParty;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Proves the zone and sector masters are really gone and the report surface
 * still works without them.
 *
 * `mkt_companies` is back — `2026_10_04_100000_recreate_mkt_companies` restores
 * it, this time as the company list the mobile forms pick from rather than a
 * mirror used to resolve a company from the employee's zone. That was the
 * requirement the original table was built for and the reason it was dropped;
 * zones and sectors have no such consumer, so those stay gone.
 */
class MarketingMasterRemovedTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_zone_and_sector_master_tables_are_gone(): void
    {
        foreach (['mkt_zones', 'mkt_sectors', 'mkt_zone_sectors'] as $table) {
            $this->assertFalse(
                Schema::hasTable($table),
                "{$table} should have been dropped by the org master revert",
            );
        }
    }

    public function test_the_company_master_is_back(): void
    {
        // The table is expected to exist again; asserting its absence would be
        // pinning the bug this migration fixes.
        $this->assertTrue(Schema::hasTable('mkt_companies'));
        $this->assertTrue(Schema::hasColumn('mkt_companies', 'source'));
        $this->assertTrue(Schema::hasColumn('mkt_companies', 'feed'));
    }

    public function test_the_name_columns_replaced_the_master_lookup(): void
    {
        foreach (['mkt_parties', 'mkt_markets'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'company_name'), "{$table}.company_name missing");
            $this->assertTrue(Schema::hasColumn($table, 'sector_name'), "{$table}.sector_name missing");
        }
    }

    public function test_a_party_reports_its_stored_names_with_no_master_present(): void
    {
        MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'Readable Names Dealer',
            'zone_id' => 7,
            'zone_name' => 'Bogura',
            'company_id' => 2,
            'company_name' => 'Demo Feed',
            'sector_id' => 13,
            'sector_name' => 'Rajshahi Depot',
            'status' => 'active',
        ]);

        $row = MktParty::query()->firstOrFail();

        $this->assertSame('Bogura', $row->zone_name);
        $this->assertSame('Demo Feed', $row->company_name);
        $this->assertSame('Rajshahi Depot', $row->sector_name);
    }

    public function test_a_market_reports_its_stored_names_with_no_master_present(): void
    {
        MktMarket::query()->create([
            'name' => 'Readable Names Market',
            'phone' => '01700000401',
            'zone_id' => 7,
            'zone_name' => 'Bogura',
            'company_id' => 1,
            'company_name' => 'Demo Poultry & Hatchery Ltd',
            'sector_id' => 11,
            'sector_name' => 'Comilla Hatchery',
        ]);

        $row = MktMarket::query()->firstOrFail();

        $this->assertSame('Bogura', $row->zone_name);
        $this->assertSame('Demo Poultry & Hatchery Ltd', $row->company_name);
        $this->assertSame('Comilla Hatchery', $row->sector_name);
    }

    public function test_the_farms_dealers_and_markets_reports_render_without_the_master(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);

        MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'Report Row Dealer',
            'zone_id' => 7,
            'zone_name' => 'Bogura',
            'company_name' => 'Demo Feed',
            'sector_name' => 'Rajshahi Depot',
            'status' => 'active',
        ]);
        MktMarket::query()->create([
            'name' => 'Report Row Market',
            'phone' => '01700000402',
            'zone_id' => 7,
            'zone_name' => 'Bogura',
            'company_name' => 'Demo Feed',
            'sector_name' => 'Rajshahi Depot',
        ]);

        $user = \App\Models\User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        foreach (['reports.markets.index', 'reports.dealers.index', 'reports.farms.index'] as $route) {
            $this->actingAs($user)
                ->get(route($route))
                ->assertOk();
        }
    }

    public function test_the_zone_filter_options_are_built_from_the_data_not_a_master(): void
    {
        // Previously harvested from `mkt_zones`, so an unsynced server rendered an
        // empty dropdown. Now it comes off the rows themselves.
        MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'Zone Option Dealer',
            'zone_id' => 42,
            'zone_name' => 'Sylhet',
            'status' => 'active',
        ]);

        $options = app(\App\Services\Reports\MarketingPartiesReportQuery::class)
            ->build(['zone_id' => 0], ['dealer'])['zones'];

        $this->assertContains('Sylhet', $options->pluck('name')->all());
        $this->assertContains(42, $options->pluck('id')->all());
    }
}
