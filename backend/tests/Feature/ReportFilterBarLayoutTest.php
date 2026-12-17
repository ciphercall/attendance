<?php

namespace Tests\Feature;

use App\Livewire\Reports\GeoTrackingReportPage;
use App\Livewire\Reports\MarketingDealerVisitsReportPage;
use App\Livewire\Reports\MarketingFarmVisitsReportPage;
use App\Livewire\Reports\MarketingMarketVisitsReportPage;
use App\Livewire\Reports\UserLocationHistoryPage;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ReportFilterBarLayoutTest extends TestCase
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

    public function test_each_visit_page_renders_the_three_row_filter_layout(): void
    {
        $user = $this->superAdmin();

        $components = [
            GeoTrackingReportPage::class,
            UserLocationHistoryPage::class,
            MarketingMarketVisitsReportPage::class,
            MarketingDealerVisitsReportPage::class,
            MarketingFarmVisitsReportPage::class,
        ];

        foreach ($components as $component) {
            $html = Livewire::actingAs($user)
                ->test($component)
                ->assertOk()
                ->html();

            $scope = strpos($html, 'data-filter-row="scope"');
            $who = strpos($html, 'data-filter-row="who"');
            $refine = strpos($html, 'data-filter-row="refine"');

            $this->assertNotFalse($scope, "{$component}: scope filter row missing");
            $this->assertNotFalse($who, "{$component}: who filter row missing");
            $this->assertNotFalse($refine, "{$component}: refine filter row missing");
            $this->assertTrue(
                $scope < $who && $who < $refine,
                "{$component}: filter rows are not ordered scope → who → refine"
            );
            $this->assertStringContainsString('wire:click="clearFilters"', $html, "{$component}: reset action missing");
        }
    }

    public function test_market_visits_clear_filter_then_clear_filters(): void
    {
        $user = $this->superAdmin();

        Livewire::actingAs($user)
            ->test(MarketingMarketVisitsReportPage::class)
            ->set('market_id', 5)
            ->set('zone_id', 3)
            ->set('status', 'completed')
            ->set('visit_type', 'order')
            ->set('geo', 'with')
            ->set('q', 'Savar')
            ->call('clearFilter', 'status')
            ->assertSet('status', 'all')
            ->assertSet('market_id', 5)
            ->call('clearFilters')
            ->assertSet('market_id', 0)
            ->assertSet('zone_id', 0)
            ->assertSet('status', 'all')
            ->assertSet('visit_type', 'all')
            ->assertSet('geo', 'all')
            ->assertSet('q', '')
            ->assertSet('date_from', now()->subDays(13)->toDateString())
            ->assertSet('date_to', now()->toDateString());
    }

    public function test_dealer_visits_clear_filters_resets_market_status_and_search(): void
    {
        $user = $this->superAdmin();

        Livewire::actingAs($user)
            ->test(MarketingDealerVisitsReportPage::class)
            ->set('market_id', 5)
            ->set('status', 'completed')
            ->set('visit_type', 'order')
            ->set('q', 'Alpha')
            ->call('clearFilters')
            ->assertSet('market_id', 0)
            ->assertSet('status', 'all')
            ->assertSet('visit_type', 'all')
            ->assertSet('q', '');
    }

    public function test_farm_visits_clear_filter_keys(): void
    {
        $user = $this->superAdmin();

        Livewire::actingAs($user)
            ->test(MarketingFarmVisitsReportPage::class)
            ->set('zone', 'North')
            ->set('survey_type', 'visit')
            ->set('farm_type', 'poultry')
            ->set('status', 'completed')
            ->set('geo', 'without')
            ->call('clearFilter', 'zone')
            ->assertSet('zone', 'all')
            ->assertSet('survey_type', 'visit')
            ->call('clearFilters')
            ->assertSet('zone', 'all')
            ->assertSet('survey_type', 'all')
            ->assertSet('farm_type', 'all')
            ->assertSet('status', 'all')
            ->assertSet('geo', 'all');
    }
}
