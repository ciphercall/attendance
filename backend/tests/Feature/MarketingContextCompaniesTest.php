<?php

namespace Tests\Feature;

use App\Models\Marketing\MktCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\ClearsSeededCompanyMaster;
use Tests\TestCase;

/**
 * The merged company list served to the mobile forms.
 *
 * Local rows and Sales rows are offered together, local first, and a name held
 * locally is never duplicated by the same name upstream.
 *
 * The curated master is seeded by a migration, so these tests clear it to
 * assert against exactly the local rows they insert.
 */
class MarketingContextCompaniesTest extends TestCase
{
    use ClearsSeededCompanyMaster;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clearSeededCompanyMaster();

        Cache::forget('marketing.sales_organisations');
    }

    /**
     * @param  array<int, array{id: int, name: string}>  $companies
     * @param  array<int, array{id: int, name: string, companyId: int|null}>  $sectors
     */
    private function fakeSales(array $companies, array $sectors = []): void
    {
        Http::fake([
            'sales.ciphercall.dev/*' => Http::response([
                'data' => [
                    'companyList' => $companies,
                    'sectorList' => [],
                    'chicks' => ['companyList' => [], 'sectorList' => []],
                    'feed' => ['companyList' => [], 'salesPointList' => $sectors],
                ],
            ]),
        ]);
    }

    public function test_local_companies_are_served(): void
    {
        MktCompany::query()->create([
            'name' => 'Kazi Farms Ltd.',
            'source' => 'manual',
            'source_id' => 1,
        ]);

        $this->fakeSales([]);

        $response = $this->getJson('/api/v1/mobile/marketing/context')->assertOk();

        $names = array_column($response->json('data.companies'), 'name');
        $this->assertContains('Kazi Farms Ltd.', $names);
    }

    public function test_a_local_name_wins_over_the_same_sales_name(): void
    {
        MktCompany::query()->create([
            'name' => 'Kazi Farms Ltd.',
            'source' => 'manual',
            'source_id' => 1,
        ]);

        $this->fakeSales([['id' => 42, 'name' => 'Kazi Farms Ltd.']]);

        $companies = $this->getJson('/api/v1/mobile/marketing/context')->json('data.companies');

        $matching = array_values(array_filter(
            $companies,
            fn (array $company) => str_contains(strtolower($company['name']), 'kazi'),
        ));

        // Offered once, not twice, and carrying the local id rather than the
        // Sales one.
        $this->assertCount(1, $matching);
        $this->assertSame('manual', $matching[0]['source']);
        $this->assertNotSame(42, $matching[0]['id']);
    }

    public function test_a_sales_only_company_is_still_offered(): void
    {
        $this->fakeSales([['id' => 8, 'name' => 'Demo Feed']]);

        $companies = $this->getJson('/api/v1/mobile/marketing/context')->json('data.companies');

        $this->assertSame('Demo Feed', $companies[0]['name']);
        $this->assertSame('sales', $companies[0]['source']);
    }

    public function test_has_sectors_is_true_only_for_a_company_with_sectors(): void
    {
        $this->fakeSales(
            [['id' => 1, 'name' => 'With Sectors Ltd.'], ['id' => 2, 'name' => 'No Sectors Ltd.']],
            [['id' => 100, 'name' => 'Depot A', 'companyId' => 1]],
        );

        $companies = $this->getJson('/api/v1/mobile/marketing/context')->json('data.companies');
        $byName = array_column($companies, 'hasSectors', 'name');

        $this->assertTrue($byName['With Sectors Ltd.']);
        $this->assertFalse($byName['No Sectors Ltd.']);
    }

    public function test_a_local_company_reports_no_sectors(): void
    {
        // A local row's id is not a Sales id, so it can never match a sector's
        // companyId. Said plainly rather than guessed at.
        MktCompany::query()->create([
            'name' => 'Kazi Farms Ltd.',
            'source' => 'manual',
            'source_id' => 1,
        ]);

        $this->fakeSales([]);

        $companies = $this->getJson('/api/v1/mobile/marketing/context')->json('data.companies');

        $this->assertFalse($companies[0]['hasSectors']);
    }

    public function test_a_retired_company_is_not_offered(): void
    {
        MktCompany::query()->create([
            'name' => 'Retired Feeds Ltd.',
            'source' => 'manual',
            'source_id' => 2,
            'is_active' => false,
        ]);

        $this->fakeSales([]);

        $companies = $this->getJson('/api/v1/mobile/marketing/context')->json('data.companies');

        $this->assertNotContains('Retired Feeds Ltd.', array_column($companies, 'name'));
    }

    public function test_the_context_still_returns_sectors_for_the_cascade(): void
    {
        $this->fakeSales(
            [['id' => 1, 'name' => 'Attendance Automation']],
            [['id' => 11, 'name' => 'Live Bird (Dhaka)', 'companyId' => 1]],
        );

        $sectors = $this->getJson('/api/v1/mobile/marketing/context')->json('data.sectors');

        $this->assertSame('Live Bird (Dhaka)', $sectors[0]['name']);
        $this->assertSame(1, $sectors[0]['companyId']);
    }
}