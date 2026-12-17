<?php

namespace Tests\Feature;

use App\Models\Marketing\MktAttachment;
use App\Models\Marketing\MktFarmSurvey;
use App\Models\Marketing\MktFollowup;
use App\Models\Marketing\MktMarket;
use App\Models\Marketing\MktParty;
use App\Models\Marketing\MktVisit;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MobileMarketingApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_marketing_create_flow_market_party_visit_survey_followup(): void
    {
        $marketResponse = $this->postJson('/api/v1/mobile/marketing/markets', [
            'name' => 'Savar Feed Market',
            'code' => 'SVM-01',
            'phone' => '01700000100',
            'employee_id' => 101,
            'division_name' => 'Dhaka',
            'district' => 'Dhaka',
            'upazila' => 'Savar',
            'union_name' => 'Shimulia',
            'village_name' => 'Bank Colony',
        ]);

        $marketResponse->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Savar Feed Market')
            ->assertJsonPath('data.divisionName', 'Dhaka')
            ->assertJsonPath('data.unionName', 'Shimulia');

        $marketId = (int) $marketResponse->json('data.id');
        $this->assertDatabaseHas('mkt_markets', ['id' => $marketId, 'code' => 'SVM-01']);

        $partyResponse = $this->postJson('/api/v1/mobile/marketing/parties', [
            'employee_id' => 101,
            'party_type' => 'dealer',
            'name' => 'Green Agro Dealer',
            'trade_name' => 'Green Agro',
            'phone' => '01700000001',
            'owner_name' => 'Karim',
            'market_id' => $marketId,
            'customer_type' => 'dealer',
            'business_type' => 'feed',
            'gelender' => 'Rahim',
            'lat' => 23.85,
            'lng' => 90.25,
            'products' => [
                [
                    'product_name' => 'Layer Feed 50kg',
                    'brand' => 'Attendance',
                    'unit' => 'bag',
                    'demand_qty' => 120,
                    'stock_qty' => 40,
                    'competitor_price' => 2850.5,
                ],
            ],
        ]);

        $partyResponse->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.partyType', 'dealer')
            ->assertJsonPath('data.createdByEmployeeId', 101)
            ->assertJsonPath('data.ownerName', 'Karim')
            ->assertJsonPath('data.customerType', 'dealer')
            ->assertJsonPath('data.businessType', 'feed')
            ->assertJsonPath('data.gelender', 'Rahim')
            ->assertJsonCount(1, 'data.products');

        $partyId = (int) $partyResponse->json('data.id');
        $this->assertDatabaseHas('mkt_parties', [
            'id' => $partyId,
            'party_type' => 'dealer',
            'customer_type' => 'dealer',
            'business_type' => 'feed',
            'gelender' => 'Rahim',
            'created_by_employee_id' => 101,
        ]);
        $this->assertDatabaseHas('mkt_party_products', [
            'party_id' => $partyId,
            'product_name' => 'Layer Feed 50kg',
        ]);

        $visitResponse = $this->postJson('/api/v1/mobile/marketing/visits', [
            'employee_id' => 101,
            'party_id' => $partyId,
            'market_id' => $marketId,
            'visit_date' => '2026-07-29',
            'visit_type' => 'order',
            'check_in_lat' => 23.85,
            'check_in_lng' => 90.25,
            'purpose' => 'Stock check',
            'objective' => 'Check stock and take order',
            'products' => [
                [
                    'product_name' => 'Layer Feed 50kg',
                    'unit' => 'bag',
                    'observed_stock' => 38,
                    'order_qty' => 20,
                ],
            ],
        ]);

        $visitResponse->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.employeeId', 101)
            ->assertJsonPath('data.visitType', 'order')
            ->assertJsonPath('data.objective', 'Check stock and take order')
            ->assertJsonCount(1, 'data.products');

        $visitId = (int) $visitResponse->json('data.id');
        $this->assertDatabaseHas('mkt_visits', ['id' => $visitId, 'party_id' => $partyId]);
        $this->assertNotEmpty($visitResponse->json('data.visitNo'));
        $this->assertNotEmpty($visitResponse->json('data.publicId'));

        $surveyResponse = $this->postJson('/api/v1/mobile/marketing/farm-surveys', [
            'employee_id' => 101,
            'party_id' => $partyId,
            'visit_id' => $visitId,
            'survey_date' => '2026-07-29',
            'farm_type' => 'layer',
            'bird_capacity' => 5000,
            'current_birds' => 4200,
            'biosecurity_rating' => 4,
            'disease_present' => false,
            'fcr' => 1.85,
            'metrics' => [
                [
                    'metric_key' => 'feed_fcr',
                    'metric_label' => 'FCR',
                    'value_number' => 1.85,
                    'unit' => 'ratio',
                ],
                [
                    'metric_key' => 'mortality_note',
                    'metric_label' => 'Mortality note',
                    'value_text' => 'Low this week',
                ],
            ],
        ]);

        $surveyResponse->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.biosecurityRating', 4)
            ->assertJsonPath('data.diseasePresent', false)
            ->assertJsonCount(2, 'data.metrics');

        $surveyId = (int) $surveyResponse->json('data.id');
        $this->assertDatabaseHas('mkt_farm_surveys', ['id' => $surveyId, 'farm_type' => 'layer']);
        $this->assertDatabaseHas('mkt_survey_values', [
            'farm_survey_id' => $surveyId,
            'metric_key' => 'feed_fcr',
        ]);

        $followupResponse = $this->postJson('/api/v1/mobile/marketing/followups', [
            'employee_id' => 101,
            'party_id' => $partyId,
            'visit_id' => $visitId,
            'due_date' => '2026-08-05',
            'action_type' => 'delivery',
            'priority' => 'high',
            'description' => 'Deliver ordered bags',
            'notes' => 'Deliver ordered bags',
        ]);

        $followupResponse->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.title', 'delivery')
            ->assertJsonPath('data.priority', 'high');

        $this->assertDatabaseHas('mkt_followups', [
            'party_id' => $partyId,
            'action_type' => 'delivery',
            'status' => 'open',
        ]);

        $this->getJson('/api/v1/mobile/marketing/parties?employee_id=101&party_type=dealer')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'records');

        $this->getJson('/api/v1/mobile/marketing/visits?employee_id=101&from=2026-07-01&to=2026-07-31')
            ->assertOk()
            ->assertJsonCount(1, 'records');

        $this->assertInstanceOf(MktMarket::class, MktMarket::query()->find($marketId));
        $this->assertInstanceOf(MktParty::class, MktParty::query()->find($partyId));
        $this->assertInstanceOf(MktVisit::class, MktVisit::query()->find($visitId));
        $this->assertInstanceOf(MktFarmSurvey::class, MktFarmSurvey::query()->find($surveyId));
        $this->assertInstanceOf(MktFollowup::class, MktFollowup::query()->first());
    }

    public function test_visit_check_in_and_check_out(): void
    {
        $party = MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'Check In Dealer',
            'created_by_employee_id' => 202,
            'owner_employee_id' => 202,
            'status' => 'active',
        ]);

        $visit = MktVisit::query()->create([
            'party_id' => $party->id,
            'employee_id' => 202,
            'visit_date' => '2026-07-30',
            'visit_type' => 'regular',
            'status' => 'draft',
        ]);

        $checkIn = $this->postJson("/api/v1/mobile/marketing/visits/{$visit->id}/check-in", [
            'check_in_lat' => 23.81,
            'check_in_lng' => 90.41,
        ]);

        $checkIn->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'in_progress');

        $this->assertNotNull($checkIn->json('data.checkInAt'));
        $this->assertDatabaseHas('mkt_visits', [
            'id' => $visit->id,
            'status' => 'in_progress',
        ]);

        $checkOut = $this->postJson("/api/v1/mobile/marketing/visits/{$visit->id}/check-out", [
            'check_out_lat' => 23.82,
            'check_out_lng' => 90.42,
            'findings' => 'Stock ok',
            'result' => 'Order placed',
        ]);

        $checkOut->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.findings', 'Stock ok');

        $this->assertNotNull($checkOut->json('data.checkOutAt'));
        $this->assertDatabaseHas('mkt_visits', [
            'id' => $visit->id,
            'status' => 'completed',
        ]);
    }

    public function test_party_create_requires_employee_id(): void
    {
        $response = $this->postJson('/api/v1/mobile/marketing/parties', [
            'party_type' => 'dealer',
            'name' => 'No Employee Party',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['employee_id'], 'errors');
    }

    public function test_attachment_upload_converts_to_webp_when_gd_available(): void
    {
        if (! function_exists('imagewebp')) {
            $this->markTestSkipped('PHP GD imagewebp() is not available in this test runtime.');
        }

        Storage::fake('public');

        $party = MktParty::query()->create([
            'party_type' => 'farm',
            'name' => 'Photo Farm',
            'created_by_employee_id' => 55,
            'owner_employee_id' => 55,
            'status' => 'active',
        ]);

        $response = $this->post('/api/v1/mobile/marketing/attachments', [
            'attachable_type' => 'party',
            'attachable_id' => $party->id,
            'employee_id' => 55,
            'file_type' => 'photo',
            'photos' => [
                UploadedFile::fake()->image('shed.png', 80, 60),
            ],
        ], [
            'Accept' => 'application/json',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'records')
            ->assertJsonPath('records.0.fileType', 'photo');

        $path = (string) $response->json('records.0.path');
        $this->assertStringEndsWith('.webp', $path);
        $this->assertSame('image/webp', $response->json('records.0.mimeType'));
        Storage::disk('public')->assertExists($path);

        $this->assertDatabaseHas('mkt_attachments', [
            'attachable_id' => $party->id,
            'mime_type' => 'image/webp',
            'file_type' => 'photo',
        ]);
        $this->assertInstanceOf(MktAttachment::class, MktAttachment::query()->first());
    }

    public function test_farm_visit_report_creates_visit_when_visit_id_omitted(): void
    {
        $dealer = MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'Bismillah Demo Feed',
            'phone' => '01710000001',
            'address' => 'Sreenagar',
            'created_by_employee_id' => 301,
            'owner_employee_id' => 301,
            'status' => 'active',
        ]);

        $farm = MktParty::query()->create([
            'party_type' => 'farm',
            'name' => 'Md. Sweet Farm',
            'owner_name' => 'Md. Sweet',
            'phone' => '01710000002',
            'address' => 'Munshiganj',
            'parent_party_id' => $dealer->id,
            'created_by_employee_id' => 301,
            'owner_employee_id' => 301,
            'status' => 'active',
        ]);

        $response = $this->postJson('/api/v1/mobile/marketing/farm-surveys', [
            'employee_id' => 301,
            'party_id' => $farm->id,
            'dealer_party_id' => $dealer->id,
            'survey_date' => '2026-08-22',
            'survey_type' => 'poultry',
            'breed' => 'Cobb 500',
            'doc_company' => 'Demo Hatchery',
            'feed_company' => 'Demo Feed',
            'quantity' => 2000,
            'age_days' => 21,
            'total_mortality' => 40,
            'present_mortality' => 2,
            'mortality_percent' => 2,
            'rest_of_birds' => 1960,
            'biosecurity_rating' => 4,
            'territory' => 'Munshiganj East',
            'zone' => 'Dhaka South',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.breed', 'Cobb 500')
            ->assertJsonPath('data.dealerPartyId', $dealer->id)
            ->assertJsonPath('data.territory', 'Munshiganj East');

        $this->assertNotEmpty($response->json('data.visitId'));
        $this->assertDatabaseHas('mkt_visits', [
            'id' => $response->json('data.visitId'),
            'party_id' => $farm->id,
            'visit_type' => 'survey',
            'status' => 'completed',
        ]);

        $this->getJson('/api/v1/mobile/marketing/farm-surveys/'.$response->json('data.id'))
            ->assertOk()
            ->assertJsonPath('data.feedCompany', 'Demo Feed');

        $this->getJson('/api/v1/mobile/marketing/parties/'.$farm->id)
            ->assertOk()
            ->assertJsonPath('data.parentPartyName', 'Bismillah Demo Feed')
            ->assertJsonPath('data.parentPartyPhone', '01710000001');
    }

    public function test_parties_can_be_filtered_by_market_id(): void
    {
        $market = MktMarket::query()->create([
            'name' => 'Filter Market',
            'status' => 'active',
        ]);
        $other = MktMarket::query()->create([
            'name' => 'Other Market',
            'status' => 'active',
        ]);

        MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'In Market Dealer',
            'market_id' => $market->id,
            'created_by_employee_id' => 401,
            'owner_employee_id' => 401,
            'status' => 'active',
        ]);
        MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'Other Dealer',
            'market_id' => $other->id,
            'created_by_employee_id' => 401,
            'owner_employee_id' => 401,
            'status' => 'active',
        ]);

        $this->getJson('/api/v1/mobile/marketing/parties?market_id='.$market->id)
            ->assertOk()
            ->assertJsonCount(1, 'records')
            ->assertJsonPath('records.0.name', 'In Market Dealer');
    }

    public function test_market_store_and_update_with_intel_fields(): void
    {
        $response = $this->postJson('/api/v1/mobile/marketing/markets', [
            'name' => 'Narsingdi Poultry Hub',
            'phone' => '01700000101',
            'zone_id' => 7,
            'zone_name' => 'Dhaka North',
            'feed_share_percent' => 42.5,
            'chicks_share_percent' => 30.5,
            'product_types' => ['feed', 'chicks'],
            'feed_dealer_count' => 12,
            'chicks_dealer_count' => 4,
            'broiler_farm_count' => 60,
            'layer_farm_count' => 25,
            'color_farm_count' => 8,
            'cock_farm_count' => 2,
            'competitor_companies' => [
                ['name' => 'Rival Feeds', 'share_percent' => 35.5, 'note' => 'Strong in broiler'],
                ['name' => 'Other Co'],
            ],
            'employee_id' => 77,
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.zoneId', 7)
            ->assertJsonPath('data.zoneName', 'Dhaka North')
            ->assertJsonPath('data.feedSharePercent', 42.5)
            ->assertJsonPath('data.chicksSharePercent', 30.5)
            ->assertJsonPath('data.productTypes', ['feed', 'chicks'])
            ->assertJsonPath('data.feedDealerCount', 12)
            ->assertJsonPath('data.chicksDealerCount', 4)
            ->assertJsonPath('data.broilerFarmCount', 60)
            ->assertJsonPath('data.layerFarmCount', 25)
            ->assertJsonPath('data.colorFarmCount', 8)
            ->assertJsonPath('data.cockFarmCount', 2)
            ->assertJsonPath('data.competitorCompanies.0.name', 'Rival Feeds')
            ->assertJsonPath('data.competitorCompanies.0.share_percent', 35.5)
            ->assertJsonPath('data.createdByEmployeeId', 77)
            ->assertJsonPath('data.updatedByEmployeeId', 77);

        $marketId = (int) $response->json('data.id');
        $this->assertDatabaseHas('mkt_markets', [
            'id' => $marketId,
            'zone_id' => 7,
            'zone_name' => 'Dhaka North',
            'broiler_farm_count' => 60,
            'updated_by_employee_id' => 77,
        ]);

        $update = $this->putJson('/api/v1/mobile/marketing/markets/'.$marketId, [
            'zone_name' => 'Dhaka Central',
            'feed_share_percent' => 51.25,
            'layer_farm_count' => 33,
            'employee_id' => 78,
        ]);

        $update->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Narsingdi Poultry Hub')
            ->assertJsonPath('data.zoneName', 'Dhaka Central')
            ->assertJsonPath('data.feedSharePercent', 51.25)
            ->assertJsonPath('data.layerFarmCount', 33)
            ->assertJsonPath('data.feedDealerCount', 12)
            ->assertJsonPath('data.updatedByEmployeeId', 78);

        $this->assertDatabaseHas('mkt_markets', [
            'id' => $marketId,
            'zone_name' => 'Dhaka Central',
            'layer_farm_count' => 33,
            'updated_by_employee_id' => 78,
        ]);
    }

    public function test_market_show_returns_creator_and_attachments(): void
    {
        $market = MktMarket::query()->create([
            'name' => 'Show Me Market',
            'phone' => '01612345678',
            'status' => 'active',
            'created_by_employee_id' => 55,
            'updated_by_employee_id' => 55,
        ]);

        $this->getJson('/api/v1/mobile/marketing/markets/'.$market->id)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $market->id)
            ->assertJsonPath('data.name', 'Show Me Market')
            ->assertJsonPath('data.createdByEmployeeId', 55)
            ->assertJsonPath('data.attachments', []);

        $this->getJson('/api/v1/mobile/marketing/markets/999999')
            ->assertNotFound()
            ->assertJsonPath('success', false);
    }

    public function test_list_endpoints_return_the_records_attachments(): void
    {
        // The app shows photos on the marketing grids and list rows, so every
        // index inlines the same attachment shape the show endpoints return.
        $party = MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'Photo Dealer',
            'created_by_employee_id' => 55,
            'owner_employee_id' => 55,
            'status' => 'active',
        ]);

        $market = MktMarket::query()->create([
            'name' => 'Photo Market',
            'phone' => '01612345670',
            'status' => 'active',
            'created_by_employee_id' => 55,
            'updated_by_employee_id' => 55,
        ]);

        $visit = MktVisit::query()->create([
            'party_id' => $party->id,
            'employee_id' => 55,
            'visit_date' => '2026-10-07',
            'visit_type' => 'regular',
            'status' => 'completed',
        ]);

        $survey = MktFarmSurvey::query()->create([
            'party_id' => $party->id,
            'employee_id' => 55,
            'survey_date' => '2026-10-07',
            'survey_type' => 'poultry',
            'status' => 'completed',
        ]);

        $followup = MktFollowup::query()->create([
            'party_id' => $party->id,
            'employee_id' => 55,
            'title' => 'Check feed stock',
            'action_type' => 'visit',
            'status' => 'open',
        ]);

        foreach ([
            ['party', $party],
            ['market', $market],
            ['visit', $visit],
            ['survey', $survey],
            ['followup', $followup],
        ] as [$alias, $model]) {
            MktAttachment::query()->create([
                'attachable_type' => get_class($model),
                'attachable_id' => $model->id,
                'file_type' => 'photo',
                'path' => "marketing/{$alias}/{$model->id}/shed.webp",
                'url' => "https://example.test/storage/marketing/{$alias}/{$model->id}/shed.webp",
                'mime_type' => 'image/webp',
                'caption' => 'Shed photo',
                'uploaded_by_employee_id' => 55,
            ]);
        }

        $this->getJson('/api/v1/mobile/marketing/parties?party_type=dealer')
            ->assertOk()
            ->assertJsonCount(1, 'records')
            ->assertJsonPath('records.0.attachments.0.fileType', 'photo')
            ->assertJsonPath('records.0.attachments.0.mimeType', 'image/webp')
            ->assertJsonPath('records.0.attachments.0.caption', 'Shed photo');

        $this->getJson('/api/v1/mobile/marketing/markets?q=Photo Market')
            ->assertOk()
            ->assertJsonPath(
                'records.0.attachments.0.url',
                'https://example.test/storage/marketing/market/'.$market->id.'/shed.webp'
            );

        $this->getJson('/api/v1/mobile/marketing/visits?party_id='.$party->id)
            ->assertOk()
            ->assertJsonPath('records.0.attachments.0.fileType', 'photo');

        $this->getJson('/api/v1/mobile/marketing/farm-surveys?party_id='.$party->id)
            ->assertOk()
            ->assertJsonPath('records.0.attachments.0.fileType', 'photo');

        $this->getJson('/api/v1/mobile/marketing/followups?party_id='.$party->id)
            ->assertOk()
            ->assertJsonPath('records.0.attachments.0.fileType', 'photo');

        // A record with no photos still returns an empty list, never a
        // missing key — the app relies on the shape.
        MktMarket::query()->create([
            'name' => 'Bare Market',
            'phone' => '01612345671',
            'status' => 'active',
        ]);

        $this->getJson('/api/v1/mobile/marketing/markets?q=Bare Market')
            ->assertOk()
            ->assertJsonPath('records.0.attachments', []);
    }

    public function test_markets_can_be_filtered_by_employee_id(): void
    {
        MktMarket::query()->create([
            'name' => 'Mine Market',
            'phone' => '01600000001',
            'status' => 'active',
            'created_by_employee_id' => 111,
            'updated_by_employee_id' => 111,
        ]);

        MktMarket::query()->create([
            'name' => 'Someone Else Market',
            'phone' => '01600000002',
            'status' => 'active',
            'created_by_employee_id' => 222,
            'updated_by_employee_id' => 222,
        ]);

        $this->getJson('/api/v1/mobile/marketing/markets?employee_id=111')
            ->assertOk()
            ->assertJsonCount(1, 'records')
            ->assertJsonPath('records.0.name', 'Mine Market');
    }

    public function test_markets_can_be_filtered_by_zone_id(): void
    {
        MktMarket::query()->create([
            'name' => 'Zone A Market',
            'zone_id' => 5,
            'zone_name' => 'Zone A',
            'status' => 'active',
        ]);
        MktMarket::query()->create([
            'name' => 'Zone B Market',
            'zone_id' => 6,
            'zone_name' => 'Zone B',
            'status' => 'active',
        ]);
        MktMarket::query()->create([
            'name' => 'No Zone Market',
            'status' => 'active',
        ]);

        $this->getJson('/api/v1/mobile/marketing/markets?zone_id=5')
            ->assertOk()
            ->assertJsonCount(1, 'records')
            ->assertJsonPath('records.0.name', 'Zone A Market')
            ->assertJsonPath('records.0.zoneId', 5)
            ->assertJsonPath('records.0.zoneName', 'Zone A');
    }

    public function test_party_store_persists_the_officers_own_company_and_sector(): void
    {
        // The officer picks the company; the sector cascades from it. Both ids
        // and names are stored verbatim — there is no local org master left to
        // translate them against, and the reports read the names.
        $response = $this->postJson('/api/v1/mobile/marketing/parties', [
            'employee_id' => 88,
            'party_type' => 'dealer',
            'name' => 'Demo Feed Dealer',
            'phone' => '01700000301',
            'zone_id' => 9,
            'zone_name' => 'Chattogram South',
            'company_id' => 2,
            'company_name' => 'Demo Feed',
            'sector_id' => 13,
            'sector_name' => 'Rajshahi Depot',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.companyId', 2)
            ->assertJsonPath('data.companyName', 'Demo Feed')
            ->assertJsonPath('data.sectorId', 13)
            ->assertJsonPath('data.sectorName', 'Rajshahi Depot');

        $this->assertDatabaseHas('mkt_parties', [
            'id' => (int) $response->json('data.id'),
            'company_id' => 2,
            'company_name' => 'Demo Feed',
            'sector_id' => 13,
            'sector_name' => 'Rajshahi Depot',
        ]);
    }

    public function test_party_update_omitting_the_org_fields_keeps_the_stored_values(): void
    {
        $party = MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'Existing Org Dealer',
            'phone' => '01700000302',
            'zone_id' => 9,
            'zone_name' => 'Chattogram South',
            'company_id' => 2,
            'company_name' => 'Demo Feed',
            'sector_id' => 13,
            'sector_name' => 'Rajshahi Depot',
            'created_by_employee_id' => 88,
            'owner_employee_id' => 88,
            'status' => 'active',
        ]);

        // A PUT that never mentions the org keys must not blank them. The phone
        // rides along because it is required on update, not because it is under
        // test.
        $this->putJson("/api/v1/mobile/marketing/parties/{$party->id}", [
            'name' => 'Renamed Org Dealer',
            'phone' => '01700000302',
        ])->assertOk()
            ->assertJsonPath('data.name', 'Renamed Org Dealer')
            ->assertJsonPath('data.companyName', 'Demo Feed')
            ->assertJsonPath('data.sectorName', 'Rajshahi Depot')
            ->assertJsonPath('data.zoneName', 'Chattogram South');
    }

    public function test_market_store_persists_the_chosen_company_and_sector(): void
    {
        $response = $this->postJson('/api/v1/mobile/marketing/markets', [
            'name' => 'Org Tagged Market',
            'phone' => '01700000303',
            'employee_id' => 101,
            'zone_id' => 9,
            'zone_name' => 'Chattogram South',
            'company_id' => 1,
            'company_name' => 'Demo Poultry & Hatchery Ltd',
            'sector_id' => 11,
            'sector_name' => 'Comilla Hatchery',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.companyName', 'Demo Poultry & Hatchery Ltd')
            ->assertJsonPath('data.sectorName', 'Comilla Hatchery');

        $this->assertDatabaseHas('mkt_markets', [
            'id' => (int) $response->json('data.id'),
            'company_name' => 'Demo Poultry & Hatchery Ltd',
            'sector_name' => 'Comilla Hatchery',
        ]);
    }

    public function test_party_store_accepts_zone_fields(): void
    {
        $response = $this->postJson('/api/v1/mobile/marketing/parties', [
            'employee_id' => 88,
            'party_type' => 'dealer',
            'name' => 'Zoned Dealer',
            'phone' => '01700000102',
            'zone_id' => 9,
            'zone_name' => 'Chattogram South',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.zoneId', 9)
            ->assertJsonPath('data.zoneName', 'Chattogram South');

        $this->assertDatabaseHas('mkt_parties', [
            'id' => (int) $response->json('data.id'),
            'zone_id' => 9,
            'zone_name' => 'Chattogram South',
        ]);

        MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'Other Zone Dealer',
            'zone_id' => 10,
            'zone_name' => 'Chattogram North',
            'created_by_employee_id' => 88,
            'owner_employee_id' => 88,
            'status' => 'active',
        ]);

        $this->getJson('/api/v1/mobile/marketing/parties?zone_id=9')
            ->assertOk()
            ->assertJsonCount(1, 'records')
            ->assertJsonPath('records.0.name', 'Zoned Dealer');
    }

    public function test_visit_store_accepts_zone_and_feed_chicks_findings(): void
    {
        $party = MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'Zoned Party',
            'zone_id' => 11,
            'zone_name' => 'Khulna East',
            'created_by_employee_id' => 90,
            'owner_employee_id' => 90,
            'status' => 'active',
        ]);

        $response = $this->postJson('/api/v1/mobile/marketing/visits', [
            'employee_id' => 90,
            'party_id' => $party->id,
            'visit_date' => '2026-09-01',
            'visit_type' => 'regular',
            'feed_findings' => 'Feed stock low at dealer point',
            'chicks_findings' => 'Chicks demand rising',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.zoneId', 11)
            ->assertJsonPath('data.zoneName', 'Khulna East')
            ->assertJsonPath('data.feedFindings', 'Feed stock low at dealer point')
            ->assertJsonPath('data.chicksFindings', 'Chicks demand rising');

        $this->assertDatabaseHas('mkt_visits', [
            'id' => (int) $response->json('data.id'),
            'zone_id' => 11,
            'zone_name' => 'Khulna East',
            'feed_findings' => 'Feed stock low at dealer point',
            'chicks_findings' => 'Chicks demand rising',
        ]);

        $override = $this->postJson('/api/v1/mobile/marketing/visits', [
            'employee_id' => 90,
            'party_id' => $party->id,
            'visit_date' => '2026-09-02',
            'zone_id' => 12,
            'zone_name' => 'Khulna West',
        ]);

        $override->assertCreated()
            ->assertJsonPath('data.zoneId', 12)
            ->assertJsonPath('data.zoneName', 'Khulna West');
    }

    public function test_attachment_upload_accepts_single_image_field(): void
    {
        if (! function_exists('imagewebp')) {
            $this->markTestSkipped('PHP GD imagewebp() is not available in this test runtime.');
        }

        Storage::fake('public');

        $party = MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'Image Field Dealer',
            'created_by_employee_id' => 56,
            'owner_employee_id' => 56,
            'status' => 'active',
        ]);

        $response = $this->post('/api/v1/mobile/marketing/attachments', [
            'attachable_type' => 'party',
            'attachable_id' => $party->id,
            'employee_id' => 56,
            'image' => UploadedFile::fake()->image('counter.jpg', 80, 60),
        ], [
            'Accept' => 'application/json',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'records')
            ->assertJsonPath('records.0.mimeType', 'image/webp');

        Storage::disk('public')->assertExists((string) $response->json('records.0.path'));

        $arrayResponse = $this->post('/api/v1/mobile/marketing/attachments', [
            'attachable_type' => 'party',
            'attachable_id' => $party->id,
            'image' => [
                UploadedFile::fake()->image('front.png', 40, 40),
                UploadedFile::fake()->image('back.png', 40, 40),
            ],
        ], [
            'Accept' => 'application/json',
        ]);

        $arrayResponse->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'records');
    }

    public function test_next_code_returns_monotonic_sequence_for_a_period(): void
    {
        $first = $this->getJson('/api/v1/mobile/marketing/parties/next-code?prefix=DLR');
        $first->assertOk()
            ->assertJsonPath('success', true);

        $period = now()->format('my');

        $this->assertSame($period, $first->json('data.period'));
        $this->assertSame(1, $first->json('data.sequence'));
        $this->assertSame('DLR-'.$period.'0001', $first->json('data.code'));

        // Each call must advance, or two officers get the same dealer code.
        $second = $this->getJson('/api/v1/mobile/marketing/parties/next-code?prefix=DLR');
        $second->assertOk()->assertJsonPath('data.sequence', 2);
        $this->assertSame('DLR-'.$period.'0002', $second->json('data.code'));

        // Prefixes are independent counters.
        $farm = $this->getJson('/api/v1/mobile/marketing/parties/next-code?prefix=FMR');
        $farm->assertOk()
            ->assertJsonPath('data.sequence', 1)
            ->assertJsonPath('data.code', 'FMR-'.$period.'0001');
    }

    public function test_next_code_rejects_a_prefix_outside_the_whitelist(): void
    {
        $this->getJson('/api/v1/mobile/marketing/parties/next-code?prefix=XXX')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['prefix'], 'errors');

        // The whitelist is shared by both endpoints rather than per-resource:
        // each has its own counter, so prefixing the market endpoint with DLR
        // allocates from the dealer sequence, not a second dealer sequence.
        $this->getJson('/api/v1/mobile/marketing/parties/next-code')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['prefix'], 'errors');
    }

    public function test_market_next_code_is_a_separate_counter(): void
    {
        $period = now()->format('my');

        $market = $this->getJson('/api/v1/mobile/marketing/markets/next-code?prefix=MRK');
        $market->assertOk()
            ->assertJsonPath('data.sequence', 1)
            ->assertJsonPath('data.code', 'MRK-'.$period.'0001');

        $this->getJson('/api/v1/mobile/marketing/markets/next-code?prefix=MRK')
            ->assertOk()
            ->assertJsonPath('data.sequence', 2);
    }

    public function test_dealer_phone_is_required_and_unique(): void
    {
        $this->postJson('/api/v1/mobile/marketing/parties', [
            'employee_id' => 101,
            'party_type' => 'dealer',
            'name' => 'Phone Test Dealer',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone'], 'errors');

        $this->postJson('/api/v1/mobile/marketing/parties', [
            'employee_id' => 101,
            'party_type' => 'dealer',
            'name' => 'First Holder',
            'phone' => '01712345678',
        ])->assertCreated();

        // A second dealer may not claim the same number.
        $this->postJson('/api/v1/mobile/marketing/parties', [
            'employee_id' => 102,
            'party_type' => 'outlet',
            'name' => 'Second Holder',
            'phone' => '01712345678',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone'], 'errors');

        // A different number is fine.
        $this->postJson('/api/v1/mobile/marketing/parties', [
            'employee_id' => 102,
            'party_type' => 'dealer',
            'name' => 'Different Number',
            'phone' => '01712345679',
        ])->assertCreated();
    }

    public function test_farm_phone_is_required(): void
    {
        // Reversed from the previous "farms are exempt" rule: a farm has to be
        // findable by its number like any other party. Farm/dealer pool
        // collisions are covered in MarketingOrgScopeTest.
        $this->postJson('/api/v1/mobile/marketing/parties', [
            'employee_id' => 101,
            'party_type' => 'farm',
            'name' => 'Phone Required Farm',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone'], 'errors');

        $this->postJson('/api/v1/mobile/marketing/parties', [
            'employee_id' => 101,
            'party_type' => 'farm',
            'name' => 'Phone Provided Farm',
            'phone' => '01700000999',
        ])->assertCreated();
    }

    public function test_the_same_phone_written_differently_is_still_a_duplicate(): void
    {
        // The unique index compares raw strings, so the models normalise on
        // save. Without that, +8801712345678 and 01712345678 would both be
        // accepted for the same subscriber.
        $this->postJson('/api/v1/mobile/marketing/parties', [
            'employee_id' => 101,
            'party_type' => 'dealer',
            'name' => 'Canonical Holder',
            'phone' => '01712345678',
        ])->assertCreated();

        foreach (['+8801712345678', '008801712345678', '01712-345678', ' 01712345678 '] as $variant) {
            $this->postJson('/api/v1/mobile/marketing/parties', [
                'employee_id' => 102,
                'party_type' => 'dealer',
                'name' => 'Variant Holder',
                'phone' => $variant,
            ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['phone'], 'errors');
        }
    }

    public function test_market_phone_is_normalised_on_write_too(): void
    {
        $this->postJson('/api/v1/mobile/marketing/markets', [
            'name' => 'Canonical Market',
            'phone' => '01812345678',
            'employee_id' => 101,
        ])->assertCreated();

        $this->postJson('/api/v1/mobile/marketing/markets', [
            'name' => 'Variant Market',
            'phone' => '+8801812345678',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone'], 'errors');
    }

    public function test_phone_is_stored_normalised(): void
    {
        // The stored form is what makes the unique index comparable at all.
        $response = $this->postJson('/api/v1/mobile/marketing/parties', [
            'employee_id' => 101,
            'party_type' => 'dealer',
            'name' => 'Stored Form',
            'phone' => '+8801712-345678',
        ])->assertCreated();

        $this->assertSame('01712345678', $response->json('data.phone'));
    }

    public function test_soft_deleted_party_releases_their_phone(): void
    {
        $party = MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'Departed Dealer',
            'phone' => '01799998888',
            'created_by_employee_id' => 101,
            'owner_employee_id' => 101,
            'status' => 'active',
        ]);

        $party->delete();

        $this->postJson('/api/v1/mobile/marketing/parties', [
            'employee_id' => 102,
            'party_type' => 'dealer',
            'name' => 'Replacement Dealer',
            'phone' => '01799998888',
        ])->assertCreated();
    }

    public function test_party_update_keeps_its_own_phone(): void
    {
        $party = MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'Edit Me',
            'phone' => '01755556666',
            'created_by_employee_id' => 101,
            'owner_employee_id' => 101,
            'status' => 'active',
        ]);

        // Re-saving without touching the phone must not fail against itself.
        $this->putJson('/api/v1/mobile/marketing/parties/'.$party->id, [
            'name' => 'Edit Me Renamed',
            'phone' => '01755556666',
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Edit Me Renamed');

        // Taking someone else's number is still rejected.
        MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'Other Dealer',
            'phone' => '01777778888',
            'created_by_employee_id' => 101,
            'owner_employee_id' => 101,
            'status' => 'active',
        ]);

        $this->putJson('/api/v1/mobile/marketing/parties/'.$party->id, [
            'phone' => '01777778888',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone'], 'errors');
    }

    public function test_market_phone_is_required_and_unique(): void
    {
        $this->postJson('/api/v1/mobile/marketing/markets', ['name' => 'No Phone Market'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone'], 'errors');

        $this->postJson('/api/v1/mobile/marketing/markets', [
            'name' => 'Phone Market',
            'phone' => '01888889999',
            'employee_id' => 101,
        ])->assertCreated();

        $this->postJson('/api/v1/mobile/marketing/markets', [
            'name' => 'Clashing Market',
            'phone' => '01888889999',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone'], 'errors');
    }

    public function test_market_search_matches_phone(): void
    {
        MktMarket::query()->create([
            'name' => 'Kabirganj Market',
            'phone' => '01912121212',
            'status' => 'active',
        ]);

        $this->getJson('/api/v1/mobile/marketing/markets?q=01912121212')
            ->assertOk()
            ->assertJsonCount(1, 'records')
            ->assertJsonPath('records.0.phone', '01912121212');
    }

    public function test_market_update_keeps_its_own_phone(): void
    {
        $market = MktMarket::query()->create([
            'name' => 'Self Compare Market',
            'phone' => '01444445555',
            'status' => 'active',
        ]);

        $this->putJson('/api/v1/mobile/marketing/markets/'.$market->id, [
            'feed_share_percent' => 20.5,
        ])->assertOk()->assertJsonPath('data.phone', '01444445555');
    }

    public function test_attachment_upload_accepts_market_as_attachable(): void
    {
        if (! function_exists('imagewebp')) {
            $this->markTestSkipped('PHP GD imagewebp() is not available in this test runtime.');
        }

        Storage::fake('public');

        $market = MktMarket::query()->create([
            'name' => 'Photo Market',
            'phone' => '01333334444',
            'status' => 'active',
        ]);

        $response = $this->post('/api/v1/mobile/marketing/attachments', [
            'attachable_type' => 'market',
            'attachable_id' => $market->id,
            'employee_id' => 90,
            'file_type' => 'photo',
            'photos' => [
                UploadedFile::fake()->image('entrance.png', 80, 60),
            ],
        ], [
            'Accept' => 'application/json',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'records')
            ->assertJsonPath('records.0.mimeType', 'image/webp');

        Storage::disk('public')->assertExists((string) $response->json('records.0.path'));
    }
}
