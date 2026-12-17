<?php

namespace Tests\Feature;

use App\Models\Marketing\MktFarmSurvey;
use App\Models\Marketing\MktParty;
use App\Models\User;
use App\Services\Reports\MarketingFarmSurveysReportQuery;
use App\Services\Reports\MarketingPartiesReportQuery;
use App\Support\Marketing\FarmType;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FarmTypeFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_farm_type_values_and_labels(): void
    {
        $this->assertSame(['regular_farm', 'model_farm', 'other_farm'], FarmType::VALUES);
        $this->assertSame('Regular farm', FarmType::label('regular_farm'));
        $this->assertSame('Model farm', FarmType::label('model_farm'));
        $this->assertSame('Other farm', FarmType::label('other_farm'));
        $this->assertSame('—', FarmType::label(null));
        $this->assertTrue(FarmType::isValid('model_farm'));
        $this->assertFalse(FarmType::isValid('broiler'));
    }

    public function test_farm_options_include_all_and_none_buckets(): void
    {
        $values = array_column(FarmType::options(), 'value');

        $this->assertSame(['all', 'regular_farm', 'model_farm', 'other_farm', 'none'], $values);
    }

    public function test_farms_index_filters_by_farm_type(): void
    {
        MktParty::query()->create([
            'party_type' => 'farm',
            'name' => 'Regular Farm A',
            'visit_type' => 'regular_farm',
            'farm_type' => 'broiler',
            'status' => 'active',
        ]);
        MktParty::query()->create([
            'party_type' => 'farm',
            'name' => 'Model Farm B',
            'visit_type' => 'model_farm',
            'farm_type' => 'layer',
            'status' => 'active',
        ]);

        $query = app(MarketingPartiesReportQuery::class);

        $all = $query->build(['visit_type' => 'all'], ['farm', 'farmer']);
        $this->assertCount(2, $all['rows']);

        $model = $query->build(['visit_type' => 'model_farm'], ['farm', 'farmer']);
        $this->assertCount(1, $model['rows']);
        $this->assertSame('Model Farm B', $model['rows']->first()['name']);
        $this->assertSame('Model farm', $model['rows']->first()['visit_type']);
        $this->assertSame('model_farm', $model['rows']->first()['visit_type_raw']);
    }

    public function test_farms_filter_bucket_none_selects_unset_rows(): void
    {
        MktParty::query()->create([
            'party_type' => 'farm',
            'name' => 'Unset Farm',
            'visit_type' => null,
            'status' => 'active',
        ]);
        MktParty::query()->create([
            'party_type' => 'farm',
            'name' => 'Other Farm',
            'visit_type' => 'other_farm',
            'status' => 'active',
        ]);

        $report = app(MarketingPartiesReportQuery::class)->build(['visit_type' => 'none'], ['farm']);

        $this->assertCount(1, $report['rows']);
        $this->assertSame('Unset Farm', $report['rows']->first()['name']);
    }

    public function test_farms_row_carries_expandable_detail_payload(): void
    {
        MktParty::query()->create([
            'party_type' => 'farm',
            'name' => 'Detail Farm',
            'visit_type' => 'regular_farm',
            'farm_type' => 'broiler',
            'phone' => '01710000123',
            'status' => 'active',
        ]);

        $row = app(MarketingPartiesReportQuery::class)
            ->build([], ['farm'])['rows']
            ->first();

        $this->assertArrayHasKey('detail', $row);
        $this->assertSame('Regular farm', $row['detail']['fields']['Farm type']);
        $this->assertSame('broiler', $row['detail']['fields']['Farm category']);
        $this->assertSame('01710000123', $row['detail']['fields']['Phone']);
        $this->assertIsArray($row['detail']['photos']);
        // Route exists in this app, so the expandable panel can link out.
        $this->assertNotNull($row['detail']['href']);
        $this->assertArrayHasKey('stats', $row['detail']);
    }

    public function test_farm_visits_filter_by_farm_type_through_the_party(): void
    {
        $modelFarm = MktParty::query()->create([
            'party_type' => 'farm',
            'name' => 'Model Farm Visit',
            'visit_type' => 'model_farm',
            'status' => 'active',
        ]);
        $regularFarm = MktParty::query()->create([
            'party_type' => 'farm',
            'name' => 'Regular Farm Visit',
            'visit_type' => 'regular_farm',
            'status' => 'active',
        ]);

        foreach ([$modelFarm, $regularFarm] as $party) {
            MktFarmSurvey::query()->create([
                'party_id' => $party->id,
                'employee_id' => 42,
                'survey_date' => now()->toDateString(),
                'survey_type' => 'poultry',
                'farm_type' => 'broiler',
                'status' => 'completed',
            ]);
        }

        $query = app(MarketingFarmSurveysReportQuery::class);

        $all = $query->build([]);
        $this->assertCount(2, $all['rows']);

        $filtered = $query->build(['visit_type' => 'model_farm']);
        $this->assertCount(1, $filtered['rows']);
        $this->assertSame('Model Farm Visit', $filtered['rows']->first()['party_name']);
        $this->assertSame('Model farm', $filtered['rows']->first()['visit_type']);
        $this->assertSame('broiler', $filtered['rows']->first()['farm_type']);
        $this->assertArrayHasKey('detail', $filtered['rows']->first());
    }

    public function test_farms_page_renders_the_farm_type_filter(): void
    {
        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);

        MktParty::query()->create([
            'party_type' => 'farm',
            'name' => 'Rendered Farm',
            'visit_type' => 'other_farm',
            'farm_type' => 'color',
            'status' => 'active',
        ]);

        $this->actingAs($user)
            ->get(route('reports.farms.index'))
            ->assertOk()
            ->assertSee('Farm type')
            ->assertSee('Farm category')
            ->assertSee('Other farm');

        $this->actingAs($user)
            ->get(route('reports.farms.visits'))
            ->assertOk()
            ->assertSee('Farm type')
            ->assertSee('Farm category');
    }
}
