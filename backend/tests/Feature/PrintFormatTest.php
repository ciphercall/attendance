<?php

namespace Tests\Feature;

use App\Livewire\Reports\AndroidAppReportPage;
use App\Livewire\Reports\AttendanceReportPage;
use App\Livewire\Reports\GeoTrackingReportPage;
use App\Livewire\Reports\MarketingDealersReportPage;
use App\Livewire\Reports\MarketingDealerVisitsReportPage;
use App\Livewire\Reports\MarketingFarmsReportPage;
use App\Livewire\Reports\MarketingFarmVisitsReportPage;
use App\Livewire\Reports\MarketingFieldReportPage;
use App\Livewire\Reports\MarketingMarketsReportPage;
use App\Livewire\Reports\MarketingMarketVisitsReportPage;
use App\Livewire\Reports\UserLocationHistoryPage;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PrintFormatTest extends TestCase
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

    public function test_grid_document_renders_the_scm_print_format(): void
    {
        $user = $this->superAdmin();

        $this->actingAs($user)
            ->get(route('reports.location-history.grid', [
                'date_from' => now()->toDateString(),
                'date_to' => now()->toDateString(),
            ]))
            ->assertOk()
            ->assertSee('Attendance Automation')
            ->assertSee('Automated attendance and device management')
            ->assertSee('Applied Filters')
            ->assertDontSee('<h1>', false)
            ->assertSee('Prepared By')
            ->assertSee('Reviewed By')
            ->assertSee('Approved By')
            ->assertSee('Printed by '.$user->name)
            ->assertSee('background: #0f172a')
            ->assertSee('table-header-group')
            ->assertSee('page-break-inside: avoid')
            ->assertSee('@page')
            ->assertSee('12mm');
    }

    public function test_each_report_page_renders_the_letterhead_footer_and_signatures(): void
    {
        $user = $this->superAdmin();

        $components = [
            AttendanceReportPage::class,
            AndroidAppReportPage::class,
            GeoTrackingReportPage::class,
            UserLocationHistoryPage::class,
            MarketingFieldReportPage::class,
            MarketingMarketsReportPage::class,
            MarketingMarketVisitsReportPage::class,
            MarketingDealersReportPage::class,
            MarketingDealerVisitsReportPage::class,
            MarketingFarmsReportPage::class,
            MarketingFarmVisitsReportPage::class,
        ];

        foreach ($components as $component) {
            $html = Livewire::actingAs($user)
                ->test($component)
                ->assertOk()
                ->html();

            $this->assertStringContainsString('Attendance Automation', $html, "{$component}: letterhead missing");
            $this->assertStringContainsString('Automated attendance and device management', $html, "{$component}: letterhead strapline missing");
            $this->assertStringContainsString('Applied Filters', $html, "{$component}: applied-filters box missing");
            $this->assertStringNotContainsString('text-[15px] font-bold leading-tight', $html, "{$component}: report-name label still printed");
            $this->assertStringContainsString('report-print-footer', $html, "{$component}: audit footer missing");
            $this->assertStringContainsString('Printed by '.$user->name, $html, "{$component}: printed-by line missing");
            $this->assertStringContainsString('Prepared By', $html, "{$component}: signature row missing");
            $this->assertSame(1, substr_count($html, 'Prepared By'), "{$component}: signature row duplicated");
            $this->assertSame(1, substr_count($html, 'Approved By'), "{$component}: signature row duplicated");
        }
    }

    public function test_print_stylesheet_carries_the_scm_paper_rules(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertStringContainsString('@page', $css);
        $this->assertStringContainsString('size: A4 portrait', $css);
        $this->assertStringContainsString('margin: 12mm 12mm 16mm 12mm', $css);
        $this->assertStringContainsString('print-color-adjust: exact', $css);
        $this->assertStringContainsString('.report-table thead th', $css);
        $this->assertStringContainsString('background: #0f172a !important', $css);
        $this->assertStringContainsString('display: table-header-group', $css);
        $this->assertStringContainsString('.report-print-footer', $css);
        $this->assertStringContainsString('.report-print-signatures', $css);
        $this->assertStringContainsString('html.dark .report-page', $css);
    }

    public function test_new_grid_documents_render_scm_print_format(): void
    {
        $user = $this->superAdmin();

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
                ->get(route($route, [
                    'date_from' => now()->toDateString(),
                    'date_to' => now()->toDateString(),
                ]))
                ->assertOk()
                ->assertSee('Attendance Automation')
                ->assertSee('Applied Filters')
                ->assertSee('Printed by ' . $user->name);
        }
    }
}
