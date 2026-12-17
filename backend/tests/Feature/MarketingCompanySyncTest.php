<?php

namespace Tests\Feature;

use App\Models\Marketing\MktCompany;
use App\Services\Marketing\MarketingCompanySyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\ClearsSeededCompanyMaster;
use Tests\TestCase;

/**
 * The local-wins rule.
 *
 * This is the guarantee the whole feature exists to provide: a company this
 * application holds is never overwritten by a Sales sync. The curated rows carry
 * capability flags and honest `Unknown` values that Sales knows nothing about, so
 * letting an upstream row win would silently replace real data with a thinner
 * version of it.
 *
 * The master is seeded by a migration, so the table starts holding all 93
 * curated companies. These tests assert on the rows they stub in from Sales,
 * so they clear it first.
 */
class MarketingCompanySyncTest extends TestCase
{
    use ClearsSeededCompanyMaster;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearSeededCompanyMaster();
    }

    /**
     * Stubs the Sales master endpoint with the given company rows.
     *
     * @param  array<int, array{id: int, name: string}>  $companies
     */
    private function fakeSalesCompanies(array $companies): void
    {
        Http::fake([
            'sales.ciphercall.dev/*' => Http::response([
                'data' => [
                    'companyList' => $companies,
                    'sectorList' => [],
                    'subCategoryList' => [],
                    'childCategoryList' => [],
                    'salesPointList' => [],
                    'productDailyPriceList' => [],
                    'chicks' => [
                        'companyList' => [],
                        'sectorList' => [],
                    ],
                    'feed' => [
                        'companyList' => [],
                    ],
                ],
            ]),
        ]);
    }

    public function test_a_matching_sales_company_changes_nothing_at_all(): void
    {
        $created = MktCompany::query()->create([
            'name' => "People's Poultry & Hatchery Ltd.",
            'source' => 'manual',
            'source_id' => 19,
            'breeder' => null,
            'brand' => 'Demo Group',
            'synced_at' => null,
        ]);

        $this->fakeSalesCompanies([
            ['id' => 3, 'name' => "PEOPLE'S POULTRY & HATCHERY LTD."],
        ]);

        $stats = app(MarketingCompanySyncService::class)->sync();

        $this->assertSame(0, $stats['created']);
        $this->assertSame(1, $stats['skipped_local']);
        $this->assertSame(["PEOPLE'S POULTRY & HATCHERY LTD."], $stats['conflicting']);

        // Not just the row — every field on it.
        $fresh = MktCompany::query()->findOrFail($created->id);
        $this->assertSame("People's Poultry & Hatchery Ltd.", $fresh->name);
        $this->assertSame('manual', $fresh->source);
        $this->assertSame('Demo Group', $fresh->brand);
        $this->assertNull($fresh->breeder);
        $this->assertNull($fresh->synced_at, 'A protected row must not even be stamped as synced.');
    }

    public function test_an_unknown_sales_company_is_added_as_a_sales_row(): void
    {
        $this->fakeSalesCompanies([
            ['id' => 77, 'name' => 'Brand New Feeds Ltd.'],
        ]);

        $stats = app(MarketingCompanySyncService::class)->sync();

        $this->assertSame(1, $stats['created']);

        $row = MktCompany::query()->where('name', 'Brand New Feeds Ltd.')->firstOrFail();
        $this->assertSame('sales', $row->source);
        $this->assertSame(77, $row->source_id);
        $this->assertNotNull($row->synced_at);
    }

    public function test_matching_ignores_case_and_extra_whitespace(): void
    {
        MktCompany::query()->create([
            'name' => 'Kazi Farms Ltd.',
            'source' => 'manual',
            'source_id' => 1,
        ]);

        $this->fakeSalesCompanies([
            ['id' => 5, 'name' => '  kazi   FARMS ltd.  '],
        ]);

        $stats = app(MarketingCompanySyncService::class)->sync();

        $this->assertSame(0, $stats['created']);
        $this->assertSame(1, MktCompany::query()->count());
    }

    public function test_nothing_is_ever_deleted(): void
    {
        MktCompany::query()->create([
            'name' => 'Company Removed Upstream Ltd.',
            'source' => 'sales',
            'source_id' => 9,
        ]);

        $this->fakeSalesCompanies([
            ['id' => 10, 'name' => 'Someone Else Ltd.'],
        ]);

        app(MarketingCompanySyncService::class)->sync();

        // The row may already be referenced by a company_id the app wrote, and
        // there is no foreign key that would catch a removal.
        $this->assertTrue(MktCompany::query()->where('name', 'Company Removed Upstream Ltd.')->exists());
    }

    public function test_pretend_writes_nothing(): void
    {
        $this->fakeSalesCompanies([
            ['id' => 77, 'name' => 'Brand New Feeds Ltd.'],
        ]);

        $stats = app(MarketingCompanySyncService::class)->sync(pretend: true);

        $this->assertSame(1, $stats['created']);
        $this->assertSame(0, MktCompany::query()->count());
    }

    public function test_two_sales_rows_normalising_the_same_name_do_not_both_insert(): void
    {
        // `SalesApiClient` de-duplicates its own merged list with
        // `->unique('name')`, which is case-SENSITIVE and ignores whitespace, so
        // both of these reach the sync. The sync's own normalised guard is what
        // has to stop the second insert: the unique index on
        // `mkt_companies.name` would otherwise reject it mid-loop and abort the
        // whole run.
        //
        // The names differ only by case and spacing. A trailing full stop is a
        // real difference and is deliberately left alone by `normalise` — the
        // unique index would treat "Ltd." and "Ltd" as distinct too.
        $this->fakeSalesCompanies([
            ['id' => 1, 'name' => 'Duplicate Feeds Ltd'],
            ['id' => 2, 'name' => 'duplicate  FEEDS  ltd'],
        ]);

        $stats = app(MarketingCompanySyncService::class)->sync();

        $this->assertSame(1, $stats['created']);
        $this->assertSame(1, MktCompany::query()->count());
    }

    public function test_the_summary_names_the_protected_count(): void
    {
        MktCompany::query()->create(['name' => 'Kazi Farms Ltd.', 'source' => 'manual']);

        $this->fakeSalesCompanies([
            ['id' => 5, 'name' => 'Kazi Farms Ltd.'],
            ['id' => 6, 'name' => 'Other Feeds Ltd.'],
        ]);

        $sync = app(MarketingCompanySyncService::class);
        $summary = $sync->summary($sync->sync());

        // "1 kept" is the number that proves local-wins actually held.
        $this->assertStringContainsString('1 added', $summary);
        $this->assertStringContainsString('1 local kept unchanged', $summary);
    }

    public function test_normalise_collapses_whitespace_and_case(): void
    {
        $this->assertSame('kazi farms ltd.', MktCompany::normalise('  Kazi   Farms  Ltd. '));
        $this->assertSame(MktCompany::normalise('Kazi Farms Ltd.'), MktCompany::normalise('kazi farms ltd.'));
    }

    public function test_normalise_keeps_punctuation_so_distinct_names_stay_distinct(): void
    {
        // "Ltd" and "Ltd." are different companies as far as the unique index is
        // concerned, and collapsing them here would make the sync skip a company
        // that genuinely is not on file yet.
        $this->assertNotSame(
            MktCompany::normalise('Kazi Farms Ltd'),
            MktCompany::normalise('Kazi Farms Ltd.'),
        );
    }
}