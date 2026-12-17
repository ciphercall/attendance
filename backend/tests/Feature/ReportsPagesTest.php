<?php

namespace Tests\Feature;

use App\Livewire\Reports\AndroidAppReportPage;
use App\Livewire\Reports\AttendanceReportPage;
use App\Livewire\Reports\GeoPresenceBoard;
use App\Livewire\Reports\GeoTrackingReportPage;
use App\Livewire\Reports\MarketingDealersReportPage;
use App\Livewire\Reports\MarketingDealerVisitsReportPage;
use App\Livewire\Reports\MarketingFarmsReportPage;
use App\Livewire\Reports\MarketingFarmVisitsReportPage;
use App\Livewire\Reports\MarketingFieldReportPage;
use App\Livewire\Reports\MarketingMarketsReportPage;
use App\Livewire\Reports\MarketingMarketVisitsReportPage;
use App\Livewire\Reports\ReportsHubPage;
use App\Livewire\Reports\UserLocationHistoryPage;
use App\Models\AttendanceRequest;
use App\Models\ErpEmployee;
use App\Models\Marketing\MktAttachment;
use App\Models\Marketing\MktFarmSurvey;
use App\Models\Marketing\MktMarket;
use App\Models\Marketing\MktParty;
use App\Models\Marketing\MktVisit;
use App\Models\MobileAppEndpointConfig;
use App\Models\MobileFcmToken;
use App\Models\MobileLocationPing;
use App\Models\User;
use App\Services\Reports\GeoPresenceQuery;
use App\Services\Reports\GoogleMapsKey;
use App\Services\Reports\MarketingFarmSurveysReportQuery;
use App\Services\Reports\MarketingMarketsReportQuery;
use App\Services\Reports\MarketingPartiesReportQuery;
use App\Services\Reports\MarketingVisitsReportQuery;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class ReportsPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_guest_is_redirected_from_reports_hub(): void
    {
        $this->get(route('reports.hub'))->assertRedirect(route('login'));
    }

    public function test_super_admin_can_open_all_report_pages(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        $this->actingAs($user)
            ->get(route('reports.hub'))
            ->assertOk()
            ->assertSee('Reports Hub')
            ->assertSee('Attendance Report');

        $this->actingAs($user)->get(route('reports.attendance'))->assertOk()->assertSee('Attendance Report');
        $this->actingAs($user)->get(route('reports.android'))->assertOk()->assertSee('Android App Analytics');
        $this->actingAs($user)->get(route('reports.geo'))->assertOk()->assertSee('Geo Tracking');
        $this->actingAs($user)->get(route('reports.location-history'))->assertOk()->assertSee('Location History');
        $this->actingAs($user)->get(route('reports.marketing'))->assertOk()->assertSee('Marketing Field');
        $this->actingAs($user)->get(route('reports.markets.index'))->assertOk()->assertSee('Markets');
        $this->actingAs($user)->get(route('reports.markets.visits'))->assertOk()->assertSee('Market Visits');
        $this->actingAs($user)->get(route('reports.dealers.index'))->assertOk()->assertSee('Dealers');
        $this->actingAs($user)->get(route('reports.dealers.visits'))->assertOk()->assertSee('Dealer Visits');
        $this->actingAs($user)->get(route('reports.farms.index'))->assertOk()->assertSee('Farms');
        $this->actingAs($user)->get(route('reports.farms.visits'))->assertOk()->assertSee('Farm Visits');
    }

    public function test_attendance_report_kpis_and_csv_export(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        AttendanceRequest::query()->create([
            'employee_id' => 101,
            'sector_id' => 1,
            'device_type' => 'android',
            'device_identifier' => 'android-101',
            'request_date' => now()->toDateString(),
            'requested_in_time' => now()->toDateTimeString(),
            'requested_out_time' => now()->addHours(8)->toDateTimeString(),
            'face_verified' => true,
            'status' => 'pending',
            'workflow_stage' => 'Requested',
        ]);

        AttendanceRequest::query()->create([
            'employee_id' => 102,
            'sector_id' => 1,
            'device_type' => 'zkteco',
            'device_identifier' => 'SN-1',
            'request_date' => now()->toDateString(),
            'requested_in_time' => now()->toDateTimeString(),
            'status' => 'approved',
            'workflow_stage' => 'Approved',
        ]);

        Livewire::actingAs($user)
            ->test(AttendanceReportPage::class)
            ->assertOk()
            ->assertSee('Total rows')
            ->assertSee('101')
            ->call('exportCsv')
            ->assertFileDownloaded();
    }

    public function test_geo_and_marketing_pages_render_empty_datasets(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->assertOk()
            ->assertSee('No geo pings in this range');

        Livewire::actingAs($user)
            ->test(MarketingFieldReportPage::class)
            ->assertOk()
            ->assertSee('No marketing visits in this range');

        Livewire::actingAs($user)
            ->test(ReportsHubPage::class)
            ->assertOk()
            ->assertSee('attendance intelligence');
    }

    public function test_geo_report_csv_includes_ping_rows(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        MobileLocationPing::query()->create([
            'employee_id' => 55,
            'lat' => 23.81,
            'lng' => 90.41,
            'address' => 'Dhaka',
            'accuracy_m' => 12.5,
            'captured_at' => now(),
            'device_id' => 'android-55',
            'source' => 'foreground',
        ]);

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->assertSee('Dhaka')
            ->assertSee('id="geoTrackingMap"', false)
            ->call('exportCsv')
            ->assertFileDownloaded();
    }

    public function test_geo_map_receives_configured_google_maps_key(): void
    {
        config(['services.google.maps_key' => 'test-maps-key']);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->assertSee('id="geoTrackingMap"', false)
            ->assertSee('window.zktecoGoogleMapsKey', false)
            ->assertSee('test-maps-key')
            ->assertDontSee('Google Maps key is not configured');
    }

    public function test_geo_map_receives_google_maps_key_from_database_when_env_empty(): void
    {
        config(['services.google.maps_key' => '']);

        MobileAppEndpointConfig::query()->updateOrCreate(
            ['key' => GoogleMapsKey::DB_KEY],
            [
                'category' => 'web',
                'label' => 'Google Maps API key',
                'path_or_value' => 'test-db-maps-key',
                'enabled' => true,
                'sort_order' => 90,
            ],
        );

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->assertSee('id="geoTrackingMap"', false)
            ->assertSee('test-db-maps-key')
            ->assertDontSee('Google Maps key is not configured');
    }

    public function test_geo_presence_classifies_online_background_and_offline(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-16 16:00:00', 'Asia/Dhaka'));
        config([
            'app.timezone' => 'Asia/Dhaka',
            'zkteco.geo.presence.online_seconds' => 720,
            'zkteco.geo.presence.background_seconds' => 2100,
        ]);

        MobileLocationPing::query()->create([
            'employee_id' => 21,
            'lat' => 23.81,
            'lng' => 90.41,
            'captured_at' => Carbon::parse('2026-08-16 15:55:00', 'Asia/Dhaka'),
            'source' => 'foreground',
        ]);
        MobileLocationPing::query()->create([
            'employee_id' => 1904,
            'lat' => 23.81,
            'lng' => 90.41,
            'captured_at' => Carbon::parse('2026-08-16 15:40:00', 'Asia/Dhaka'),
            'source' => 'background',
        ]);
        MobileFcmToken::query()->create([
            'employee_id' => 55,
            'fcm_token' => 'token-offline-55',
            'geo_tracking_enabled' => true,
            'last_seen_at' => Carbon::parse('2026-08-16 10:00:00', 'Asia/Dhaka'),
        ]);

        $presence = app(GeoPresenceQuery::class)->classify();

        $this->assertSame([21], $presence['online']->pluck('employee_id')->all());
        $this->assertSame([1904], $presence['background']->pluck('employee_id')->all());
        $this->assertSame([55], $presence['offline']->pluck('employee_id')->all());
        $this->assertSame('never', $presence['offline']->first()['duration_label']);

        Carbon::setTestNow();
    }

    public function test_geo_page_has_employee_dropdown_and_presence_board(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        ErpEmployee::query()->create([
            'erp_employee_id' => 9001,
            'pin' => 21,
            'name' => 'Shibli',
            'emp_id' => 'emp-21',
        ]);

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->assertSee('All employees')
            ->assertSee('Shibli')
            ->assertSee('Live app presence')
            ->call('selectEmployee', 21, 'Shibli (PIN 21)')
            ->assertSet('employee_id', 21);

        Livewire::actingAs($user)
            ->test(GeoPresenceBoard::class)
            ->assertSee('Online')
            ->assertSee('App in background')
            ->assertSee('Offline');
    }

    public function test_android_attendance_and_marketing_pages_have_employee_dropdown(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        ErpEmployee::query()->create([
            'erp_employee_id' => 9002,
            'pin' => 21,
            'name' => 'Shibli',
            'emp_id' => 'emp-21',
        ]);

        Livewire::actingAs($user)
            ->test(AndroidAppReportPage::class)
            ->assertSee('All employees')
            ->assertSee('Shibli')
            ->call('selectEmployee', 21, 'Shibli (PIN 21)')
            ->assertSet('employee_id', 21)
            ->call('clearEmployee')
            ->assertSet('employee_id', 0);

        Livewire::actingAs($user)
            ->test(AttendanceReportPage::class)
            ->assertSee('All employees')
            ->assertSee('Shibli')
            ->call('selectEmployee', 21, 'Shibli (PIN 21)')
            ->assertSet('employee_id', 21);

        Livewire::actingAs($user)
            ->test(MarketingFieldReportPage::class)
            ->assertSee('All employees')
            ->assertSee('Shibli')
            ->call('selectEmployee', 21, 'Shibli (PIN 21)')
            ->assertSet('employee_id', 21);
    }

    public function test_markets_dealers_farms_list_pages_filter_and_export(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        $marketA = MktMarket::query()->create([
            'name' => 'Savar Market',
            'code' => 'SVM',
            'division_name' => 'Dhaka',
            'district' => 'Dhaka',
            'upazila' => 'Savar',
            'status' => 'active',
            'lat' => 23.85,
            'lng' => 90.25,
        ]);
        MktMarket::query()->create([
            'name' => 'Gazipur Market',
            'code' => 'GZM',
            'division_name' => 'Dhaka',
            'district' => 'Gazipur',
            'upazila' => 'Joydebpur',
            'status' => 'inactive',
            'lat' => 0,
            'lng' => 0,
        ]);

        MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'Alpha Dealer',
            'phone' => '01710000001',
            'market_id' => $marketA->id,
            'owner_employee_id' => 21,
            'created_by_employee_id' => 21,
            'status' => 'active',
            'lat' => 23.86,
            'lng' => 90.26,
        ]);
        MktParty::query()->create([
            'party_type' => 'farm',
            'name' => 'Beta Farm',
            'phone' => '01710000002',
            'market_id' => $marketA->id,
            'farm_type' => 'poultry',
            'capacity' => 5000,
            'owner_employee_id' => 21,
            'created_by_employee_id' => 21,
            'status' => 'active',
            'lat' => 23.87,
            'lng' => 90.27,
        ]);

        Livewire::actingAs($user)
            ->test(MarketingMarketsReportPage::class)
            ->assertSee('Savar Market')
            ->assertSee('Gazipur Market')
            ->set('q', 'Savar')
            ->call('applyFilters')
            ->assertSee('Savar Market')
            ->assertDontSee('Gazipur Market')
            ->call('exportCsv')
            ->assertFileDownloaded();

        Livewire::actingAs($user)
            ->test(MarketingDealersReportPage::class)
            ->assertSee('Alpha Dealer')
            ->assertDontSee('Beta Farm')
            ->call('exportCsv')
            ->assertFileDownloaded();

        Livewire::actingAs($user)
            ->test(MarketingFarmsReportPage::class)
            ->assertSee('Beta Farm')
            ->assertDontSee('Alpha Dealer')
            ->set('farm_type', 'poultry')
            ->call('applyFilters')
            ->assertSee('Beta Farm')
            ->call('exportCsv')
            ->assertFileDownloaded();

        $markets = app(MarketingMarketsReportQuery::class)->build(['q' => 'Savar']);
        $this->assertSame(1, $markets['kpis']['total']);
        $this->assertSame(1, $markets['kpis']['with_coords']);

        $dealers = app(MarketingPartiesReportQuery::class)->build([], ['dealer']);
        $this->assertSame(1, $dealers['kpis']['total']);
        $this->assertSame('Alpha Dealer', $dealers['rows']->first()['name']);
    }

    public function test_marketing_report_pages_show_uploaded_photo_thumbnails(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        $market = MktMarket::query()->create([
            'name' => 'Photo Market',
            'code' => 'PHM',
            'status' => 'active',
        ]);
        $dealer = MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'Photo Dealer',
            'phone' => '01710000009',
            'market_id' => $market->id,
            'status' => 'active',
        ]);
        $farm = MktParty::query()->create([
            'party_type' => 'farm',
            'name' => 'Photo Farm',
            'phone' => '01710000010',
            'market_id' => $market->id,
            'status' => 'active',
        ]);
        $visit = MktVisit::query()->create([
            'party_id' => $dealer->id,
            'employee_id' => 21,
            'visit_date' => Carbon::now()->toDateString(),
            'visit_type' => 'regular',
            'status' => 'completed',
        ]);
        $survey = MktFarmSurvey::query()->create([
            'party_id' => $farm->id,
            'employee_id' => 21,
            'survey_date' => Carbon::now()->toDateString(),
            'survey_type' => 'poultry',
            'status' => 'completed',
        ]);

        $attach = function ($model, string $name) {
            MktAttachment::query()->create([
                'attachable_type' => get_class($model),
                'attachable_id' => $model->id,
                'file_type' => 'photo',
                'path' => 'marketing/report-test/'.$name,
                'url' => 'https://zkteco.test/storage/marketing/report-test/'.$name,
                'mime_type' => 'image/webp',
            ]);
        };

        $attach($market, 'market.webp');
        $attach($dealer, 'dealer.webp');
        $attach($farm, 'farm.webp');
        $attach($visit, 'visit.webp');
        $attach($survey, 'survey.webp');

        $pages = [
            [MarketingMarketsReportPage::class, 'market.webp'],
            [MarketingDealersReportPage::class, 'dealer.webp'],
            [MarketingFarmsReportPage::class, 'farm.webp'],
            [MarketingMarketVisitsReportPage::class, 'visit.webp'],
            [MarketingDealerVisitsReportPage::class, 'visit.webp'],
            [MarketingFarmVisitsReportPage::class, 'survey.webp'],
        ];

        foreach ($pages as [$page, $file]) {
            Livewire::actingAs($user)
                ->test($page)
                ->assertSee('https://zkteco.test/storage/marketing/report-test/'.$file, false);
        }
    }

    public function test_visit_pages_build_map_points_and_filter_together(): void
    {
        config(['services.google.maps_key' => 'test-maps-key']);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        $market = MktMarket::query()->create([
            'name' => 'Visit Market',
            'status' => 'active',
        ]);
        $dealer = MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'Visit Dealer',
            'market_id' => $market->id,
            'status' => 'active',
            'lat' => 23.81,
            'lng' => 90.41,
        ]);
        $farm = MktParty::query()->create([
            'party_type' => 'farm',
            'name' => 'Visit Farm',
            'market_id' => $market->id,
            'status' => 'active',
            'lat' => 23.82,
            'lng' => 90.42,
        ]);

        $dealerVisit = MktVisit::query()->create([
            'party_id' => $dealer->id,
            'employee_id' => 21,
            'market_id' => $market->id,
            'visit_date' => now()->toDateString(),
            'visit_type' => 'regular',
            'check_in_at' => now(),
            'check_in_lat' => 23.811,
            'check_in_lng' => 90.411,
            'status' => 'completed',
        ]);
        MktVisit::query()->create([
            'party_id' => $dealer->id,
            'employee_id' => 22,
            'market_id' => $market->id,
            'visit_date' => now()->subDays(20)->toDateString(),
            'visit_type' => 'order',
            'status' => 'draft',
        ]);

        $linkedVisit = MktVisit::query()->create([
            'party_id' => $farm->id,
            'employee_id' => 21,
            'market_id' => $market->id,
            'visit_date' => now()->toDateString(),
            'visit_type' => 'survey',
            'check_in_at' => now(),
            'check_in_lat' => 23.821,
            'check_in_lng' => 90.421,
            'status' => 'completed',
        ]);
        MktFarmSurvey::query()->create([
            'party_id' => $farm->id,
            'dealer_party_id' => $dealer->id,
            'visit_id' => $linkedVisit->id,
            'employee_id' => 21,
            'survey_date' => now()->toDateString(),
            'survey_type' => 'poultry',
            'breed' => 'CB',
            'status' => 'completed',
        ]);

        $marketVisits = app(MarketingVisitsReportQuery::class)->build([
            'date_from' => now()->subDays(2)->toDateString(),
            'date_to' => now()->toDateString(),
        ], MarketingVisitsReportQuery::SCOPE_MARKET);
        $this->assertGreaterThanOrEqual(1, $marketVisits['kpis']['total']);
        $this->assertNotEmpty($marketVisits['map_points']);
        $this->assertTrue(collect($marketVisits['map_points'])->every(
            fn (array $point) => ($point['lat'] != 0.0 || $point['lng'] != 0.0)
        ));

        $dealerVisits = app(MarketingVisitsReportQuery::class)->build([
            'date_from' => now()->subDays(2)->toDateString(),
            'date_to' => now()->toDateString(),
            'employee_id' => 21,
        ], MarketingVisitsReportQuery::SCOPE_DEALER);
        $this->assertSame(1, $dealerVisits['kpis']['total']);
        $this->assertSame((int) $dealerVisit->id, $dealerVisits['rows']->first()['id']);

        $farmVisits = app(MarketingFarmSurveysReportQuery::class)->build([
            'date_from' => now()->subDays(2)->toDateString(),
            'date_to' => now()->toDateString(),
        ]);
        $this->assertSame(1, $farmVisits['kpis']['total']);
        $this->assertSame(1, $farmVisits['kpis']['with_geo']);
        $this->assertSame(23.821, $farmVisits['map_points'][0]['lat']);

        Livewire::actingAs($user)
            ->test(MarketingMarketVisitsReportPage::class)
            ->assertSee('id="marketVisitsMap"', false)
            ->assertSee('Visit Dealer')
            ->assertSee('test-maps-key')
            ->call('exportCsv')
            ->assertFileDownloaded();

        Livewire::actingAs($user)
            ->test(MarketingDealerVisitsReportPage::class)
            ->assertSee('id="dealerVisitsMap"', false)
            ->assertSee('Visit Dealer')
            ->call('selectEmployee', 21, 'Employee #21')
            ->call('applyFilters')
            ->assertSee('Visit Dealer');

        Livewire::actingAs($user)
            ->test(MarketingFarmVisitsReportPage::class)
            ->assertSee('id="farmVisitsMap"', false)
            ->assertSee('Visit Farm')
            ->assertSee('CB')
            ->call('exportCsv')
            ->assertFileDownloaded();
    }

    public function test_visit_grid_print_views_render_all_filtered_rows(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        $market = MktMarket::query()->create([
            'name' => 'Grid Market',
            'status' => 'active',
        ]);
        $dealer = MktParty::query()->create([
            'party_type' => 'dealer',
            'name' => 'Grid Dealer',
            'market_id' => $market->id,
            'status' => 'active',
            'lat' => 23.81,
            'lng' => 90.41,
        ]);
        $farm = MktParty::query()->create([
            'party_type' => 'farm',
            'name' => 'Grid Farm',
            'market_id' => $market->id,
            'status' => 'active',
        ]);
        $visit = MktVisit::query()->create([
            'party_id' => $dealer->id,
            'employee_id' => 21,
            'market_id' => $market->id,
            'visit_date' => now()->toDateString(),
            'visit_type' => 'regular',
            'check_in_lat' => 23.811,
            'check_in_lng' => 90.411,
            'status' => 'completed',
        ]);
        MktFarmSurvey::query()->create([
            'party_id' => $farm->id,
            'visit_id' => $visit->id,
            'employee_id' => 21,
            'survey_date' => now()->toDateString(),
            'survey_type' => 'poultry',
            'status' => 'submitted',
        ]);

        $this->actingAs($user)
            ->get(route('reports.markets.visits.grid', [
                'date_from' => now()->subDays(1)->toDateString(),
                'date_to' => now()->toDateString(),
            ]))
            ->assertOk()
            ->assertSee('Market Visits')
            ->assertSee('Grid Dealer')
            ->assertSee('Grid Market');

        $this->actingAs($user)
            ->get(route('reports.farms.visits.grid', [
                'date_from' => now()->subDays(1)->toDateString(),
                'date_to' => now()->toDateString(),
                'status' => 'submitted',
            ]))
            ->assertOk()
            ->assertSee('Farm Visits')
            ->assertSee('Grid Farm');

        // Status filter excludes non-matching rows
        $this->actingAs($user)
            ->get(route('reports.farms.visits.grid', [
                'date_from' => now()->subDays(1)->toDateString(),
                'date_to' => now()->toDateString(),
                'status' => 'cancelled',
            ]))
            ->assertOk()
            ->assertDontSee('Grid Farm');
    }

    public function test_location_history_filters_grid_and_export(): void
    {
        config(['services.google.maps_key' => 'test-maps-key']);

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        ErpEmployee::query()->create([
            'erp_employee_id' => 9007,
            'pin' => 77,
            'name' => 'Rashed',
            'emp_id' => 'emp-77',
        ]);

        MobileLocationPing::query()->create([
            'employee_id' => 77,
            'lat' => 23.81,
            'lng' => 90.41,
            'address' => 'Banani Dhaka',
            'accuracy_m' => 8.5,
            'captured_at' => now()->setTime(10, 30),
            'device_id' => 'android-77',
            'source' => 'foreground',
        ]);
        MobileLocationPing::query()->create([
            'employee_id' => 77,
            'lat' => 23.82,
            'lng' => 90.42,
            'address' => 'Uttara Dhaka',
            'accuracy_m' => 300,
            'captured_at' => now()->setTime(22, 30),
            'device_id' => 'android-77',
            'source' => 'background',
        ]);
        MobileLocationPing::query()->create([
            'employee_id' => 88,
            'lat' => 23.83,
            'lng' => 90.43,
            'address' => 'Gazipur',
            'accuracy_m' => 15,
            'captured_at' => now()->setTime(11, 0),
            'device_id' => 'android-88',
            'source' => 'fcm_wake',
        ]);

        Livewire::actingAs($user)
            ->test(UserLocationHistoryPage::class)
            ->assertSee('Location History')
            ->assertSee('id="locationHistoryMap"', false)
            ->assertSee('Banani Dhaka')
            ->assertSee('Uttara Dhaka')
            ->assertSee('Gazipur')
            ->call('selectEmployee', 77, 'Rashed (PIN 77)')
            ->call('applyFilters')
            ->assertSee('Banani Dhaka')
            ->assertDontSee('Gazipur')
            ->set('time_to', '12:00')
            ->call('applyFilters')
            ->assertSee('Banani Dhaka')
            ->assertDontSee('Uttara Dhaka')
            ->set('time_to', '')
            ->set('source', 'background')
            ->call('applyFilters')
            ->assertSee('Uttara Dhaka')
            ->assertDontSee('Banani Dhaka')
            ->call('exportCsv')
            ->assertFileDownloaded();

        $this->actingAs($user)
            ->get(route('reports.location-history.grid', [
                'date_from' => now()->toDateString(),
                'date_to' => now()->toDateString(),
                'employee_id' => 77,
                'source' => 'foreground',
            ]))
            ->assertOk()
            ->assertSee('Location History')
            ->assertSee('Banani Dhaka')
            ->assertDontSee('Uttara Dhaka')
            ->assertDontSee('Gazipur');
    }

    public function test_location_history_requires_geo_permission(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('reports.location-history'))
            ->assertForbidden();

        $this->actingAs($user)
            ->get(route('reports.location-history.grid'))
            ->assertForbidden();
    }

    public function test_new_grid_print_views_render(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        $routes = [
            'reports.markets.grid',
            'reports.markets.visits.grid',
            'reports.dealers.grid',
            'reports.dealers.visits.grid',
            'reports.farms.grid',
            'reports.farms.visits.grid',
            'reports.marketing.grid',
            'reports.followups.grid',
        ];

        foreach ($routes as $route) {
            $this->actingAs($user)
                ->get(route($route))
                ->assertOk();
        }

        $this->actingAs($user)
            ->get(route('reports.followups.index'))
            ->assertOk()
            ->assertSee('Follow-ups');
    }
}
