<?php

namespace Tests\Feature;

use App\Models\Marketing\MktFarmSurvey;
use App\Models\Marketing\MktMarket;
use App\Models\Marketing\MktParty;
use App\Models\User;
use App\Services\Reports\MarketingFarmSurveysReportQuery;
use App\Support\Reports\FarmVisitReportFields;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The report's "view details" drawer must be a complete view of the visit, not a
 * summary: every field the print page shows has to be there too, and the drawer
 * has to offer the print page itself.
 *
 * Both sides render FarmVisitReportFields, so these tests are the guard against
 * that shared definition being bypassed by a hand-written table.
 */
class FarmVisitReportDrawerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_the_drawer_payload_carries_every_print_field(): void
    {
        $survey = $this->survey();

        $report = app(MarketingFarmSurveysReportQuery::class)->build([
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
        ]);

        $row = $report['rows']->firstWhere('id', $survey->id);
        $this->assertNotNull($row, 'The fixture visit must appear in the report.');

        $detail = $row['detail'];
        $this->assertNotEmpty($detail['sections']);
        $this->assertNotEmpty($detail['header']);

        $payloadLabels = array_merge(
            array_column($detail['header'], 'label'),
            ...array_map(
                static fn (array $section): array => array_column($section['rows'], 'label'),
                $detail['sections']
            )
        );

        // Every label the print page renders must be in the drawer payload.
        $this->assertSame([], array_values(array_diff(
            FarmVisitReportFields::labels($survey->fresh(), 'Abu Tanvir'),
            $payloadLabels
        )));

        $this->assertSame(route('reports.farms.visits.print', $survey->id), $detail['print']);
    }

    public function test_the_page_embeds_the_drawer_sections(): void
    {
        $this->survey();

        $page = $this->actingAs($this->admin())->get(route('reports.farms.visits'));
        $page->assertOk();

        // The drawer is Alpine-bound: the sections must be in the payload, not
        // merely defined somewhere else.
        $page->assertSee('detail.sections', false);
        $page->assertSee('detail.header', false);

        foreach (['Identity', 'Flock', 'Shed', 'Ratings (1-5)'] as $title) {
            $page->assertSee($title, false);
        }

        // A representative value from several sections proves the real record is
        // in the payload (labels containing "/" are JSON-escaped, so avoid those).
        foreach (['Ross 308', 'Open house', 'Biosecurity', 'Territory', 'Bogura North'] as $needle) {
            $page->assertSee($needle, false);
        }
    }

    public function test_the_drawer_links_to_the_print_page_for_that_visit(): void
    {
        $survey = $this->survey();

        $this->actingAs($this->admin())
            ->get(route('reports.farms.visits'))
            ->assertOk()
            ->assertSee(route('reports.farms.visits.print', $survey->id), false)
            // The button itself, not just the URL in a script block.
            ->assertSee('Print', false);
    }

    public function test_the_print_page_shows_the_same_labels_as_the_drawer(): void
    {
        $survey = $this->survey();

        $response = $this->actingAs($this->admin())
            ->get(route('reports.farms.visits.print', $survey->id));

        $response->assertOk();

        foreach (FarmVisitReportFields::labels($survey->fresh(), 'Abu Tanvir') as $label) {
            $response->assertSee($label, false);
        }
    }

    public function test_a_sparse_visit_renders_dashes_instead_of_blank_rows(): void
    {
        $survey = $this->survey(overrides: [
            'hatch_date' => null,
            'breed' => null,
            'fcr' => null,
            'disease_present' => null,
            'notes' => null,
        ]);

        $this->actingAs($this->admin())
            ->get(route('reports.farms.visits.print', $survey->id))
            ->assertOk()
            ->assertSee('—', false);
    }

    private function admin(): User
    {
        // The super-admin flag bypasses permission gates on this page, which is
        // what the reports screens rely on (the role row is not required).
        return User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function survey(array $overrides = []): MktFarmSurvey
    {
        $market = MktMarket::query()->create([
            'name' => 'Drawer Market',
            'code' => 'DRW',
            'status' => 'active',
        ]);

        $dealer = MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'Drawer Dealer',
            'phone' => '01710000021',
            'address' => 'Dealer Road 1',
            'market_id' => $market->id,
            'status' => 'active',
        ]);

        $farm = MktParty::query()->create([
            'party_type' => 'farm',
            'name' => 'Drawer Farm',
            'trade_name' => 'Drawer Farm Trade',
            'owner_name' => 'Drawer Owner',
            'phone' => '01710000022',
            'alt_phone' => '01710000023',
            'address' => 'Farm Road 9',
            'code' => 'FRM-9',
            'market_id' => $market->id,
            'parent_party_id' => $dealer->id,
            'status' => 'active',
        ]);

        return MktFarmSurvey::query()->create(array_merge([
            'party_id' => $farm->id,
            'dealer_party_id' => $dealer->id,
            'employee_id' => 21,
            'survey_date' => Carbon::parse('2026-12-09')->toDateString(),
            'survey_type' => 'poultry',
            'farm_type' => 'broiler',
            'breed' => 'Ross 308',
            'quantity' => 11000,
            'hatch_date' => Carbon::parse('2026-11-20')->toDateString(),
            'age_days' => 19,
            'total_mortality' => 120,
            'present_mortality' => 8,
            'mortality_percent' => 0.73,
            'production_percent' => 82.5,
            'fcr' => 1.42,
            'shed_design' => 'Open house',
            'curtain_type' => 'Bamboo',
            'floor_type' => 'Soil',
            'feeder_qty' => 24,
            'drinker_qty' => 26,
            'avg_temperature' => 24.5,
            'space_note' => '5000',
            'biosecurity_rating' => 4,
            'management_rating' => 5,
            'technical_support_rating' => 3,
            'economic_solvency_rating' => 4,
            'disease_present' => false,
            'disease_details' => 'None observed',
            'problems' => 'Low feed intake on day 12',
            'notes' => 'Follow up next week',
            'comments' => 'Farmer cooperative',
            'territory' => 'Bogura North',
            'zone' => 'Rajshahi',
            'status' => 'submitted',
        ], $overrides));
    }
}
