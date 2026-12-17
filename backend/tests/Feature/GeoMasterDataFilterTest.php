<?php

namespace Tests\Feature;

use App\Livewire\Reports\GeoTrackingReportPage;
use App\Livewire\Reports\UserLocationHistoryPage;
use App\Models\ErpDepartment;
use App\Models\ErpDesignation;
use App\Models\ErpEmployee;
use App\Models\ErpSector;
use App\Models\MobileLocationPing;
use App\Models\User;
use App\Services\Reports\GeoMasterDataFilterService;
use App\Services\Reports\GeoTrackingReportQuery;
use App\Services\Reports\ReportEmployeeOptions;
use App\Services\Reports\UserLocationHistoryQuery;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class GeoMasterDataFilterTest extends TestCase
{
    use RefreshDatabase;

    private ErpSector $farmSector;

    private ErpSector $hqSector;

    private ErpDepartment $feedDept;

    private ErpDepartment $hatcheryDept;

    private ErpDesignation $managerDesignation;

    private ErpDesignation $operatorDesignation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);

        $this->farmSector = ErpSector::query()->create(['id' => 1, 'name' => 'Farm Sector']);
        $this->hqSector = ErpSector::query()->create(['id' => 2, 'name' => 'HQ Sector']);

        $this->feedDept = ErpDepartment::query()->create(['name' => 'Feed Dept']);
        $this->hatcheryDept = ErpDepartment::query()->create(['name' => 'Hatchery Dept']);

        $this->managerDesignation = ErpDesignation::query()->create([
            'name' => 'Manager',
            'department_id' => $this->feedDept->id,
        ]);
        $this->operatorDesignation = ErpDesignation::query()->create([
            'name' => 'Operator',
            'department_id' => $this->feedDept->id,
        ]);

        // Farm sector, feed dept, manager — pin 11
        ErpEmployee::query()->create([
            'erp_employee_id' => 9001,
            'pin' => 11,
            'name' => 'Rakib',
            'sector_id' => $this->farmSector->id,
            'department_id' => $this->feedDept->id,
            'designation_id' => $this->managerDesignation->id,
        ]);
        // Farm sector, feed dept, operator — pin 12
        ErpEmployee::query()->create([
            'erp_employee_id' => 9002,
            'pin' => 12,
            'name' => 'Sabbir',
            'sector_id' => $this->farmSector->id,
            'department_id' => $this->feedDept->id,
            'designation_id' => $this->operatorDesignation->id,
        ]);
        // HQ sector, hatchery dept, manager — pin 13
        ErpEmployee::query()->create([
            'erp_employee_id' => 9003,
            'pin' => 13,
            'name' => 'Tanvir',
            'sector_id' => $this->hqSector->id,
            'department_id' => $this->hatcheryDept->id,
            'designation_id' => $this->managerDesignation->id,
        ]);

        $this->ping(11, 'android-11', 'Farm HQ gate');
        $this->ping(12, 'android-12', 'Farm shed');
        $this->ping(13, 'android-13', 'HQ office');
    }

    private function ping(int $employeeId, string $device, string $address): void
    {
        MobileLocationPing::query()->create([
            'employee_id' => $employeeId,
            'lat' => 23.81,
            'lng' => 90.41,
            'address' => $address,
            'accuracy_m' => 10,
            'captured_at' => now(),
            'device_id' => $device,
            'source' => 'foreground',
        ]);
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

    public function test_no_master_data_filters_return_all_pings(): void
    {
        $report = app(GeoTrackingReportQuery::class)->build([
            'date_from' => now()->toDateString(),
            'date_to' => now()->toDateString(),
        ]);

        $this->assertSame(3, $report['kpis']['total_pings']);
    }

    public function test_sector_filter_returns_only_sector_pings(): void
    {
        $report = app(GeoTrackingReportQuery::class)->build([
            'date_from' => now()->toDateString(),
            'date_to' => now()->toDateString(),
            'sector_id' => $this->farmSector->id,
        ]);

        $this->assertSame(2, $report['kpis']['total_pings']);
        $this->assertSame(
            [11, 12],
            $report['pings']->pluck('employee_id')->sort()->values()->all()
        );
    }

    public function test_department_filter_returns_only_department_pings(): void
    {
        $report = app(GeoTrackingReportQuery::class)->build([
            'date_from' => now()->toDateString(),
            'date_to' => now()->toDateString(),
            'department_id' => $this->feedDept->id,
        ]);

        $this->assertSame(2, $report['kpis']['total_pings']);
        $this->assertSame('Farm HQ gate', $report['pings']->first()['address']);
    }

    public function test_designation_filter_returns_only_designation_pings(): void
    {
        $report = app(GeoTrackingReportQuery::class)->build([
            'date_from' => now()->toDateString(),
            'date_to' => now()->toDateString(),
            'designation_id' => $this->managerDesignation->id,
        ]);

        // Managers are Rakib (pin 11, farm) and Tanvir (pin 13, HQ)
        $this->assertSame(2, $report['kpis']['total_pings']);
        $this->assertSame(
            [11, 13],
            $report['pings']->pluck('employee_id')->sort()->values()->all()
        );
    }

    public function test_combined_department_and_designation_filters_intersect(): void
    {
        $report = app(GeoTrackingReportQuery::class)->build([
            'date_from' => now()->toDateString(),
            'date_to' => now()->toDateString(),
            'department_id' => $this->feedDept->id,
            'designation_id' => $this->managerDesignation->id,
        ]);

        $this->assertSame(1, $report['kpis']['total_pings']);
        $this->assertSame(11, $report['pings']->first()['employee_id']);
    }

    public function test_device_filter_returns_only_matching_device_pings(): void
    {
        $report = app(GeoTrackingReportQuery::class)->build([
            'date_from' => now()->toDateString(),
            'date_to' => now()->toDateString(),
            'device_id' => 'android-11',
        ]);

        $this->assertSame(1, $report['kpis']['total_pings']);
        $this->assertSame(11, $report['pings']->first()['employee_id']);
    }

    public function test_master_filter_matching_no_employees_returns_zero_pings(): void
    {
        $report = app(GeoTrackingReportQuery::class)->build([
            'date_from' => now()->toDateString(),
            'date_to' => now()->toDateString(),
            'designation_id' => 999,
        ]);

        $this->assertSame(0, $report['kpis']['total_pings']);
        $this->assertTrue($report['pings']->isEmpty());
    }

    public function test_employee_filter_combines_with_master_data_filter(): void
    {
        // Tanvir (pin 13) is HQ sector — intersecting with the farm sector yields nothing
        $report = app(GeoTrackingReportQuery::class)->build([
            'date_from' => now()->toDateString(),
            'date_to' => now()->toDateString(),
            'employee_id' => 13,
            'sector_id' => $this->farmSector->id,
        ]);
        $this->assertSame(0, $report['kpis']['total_pings']);

        // Rakib (pin 11) is farm sector — intersection keeps his ping
        $report = app(GeoTrackingReportQuery::class)->build([
            'date_from' => now()->toDateString(),
            'date_to' => now()->toDateString(),
            'employee_id' => 11,
            'sector_id' => $this->farmSector->id,
        ]);
        $this->assertSame(1, $report['kpis']['total_pings']);
        $this->assertSame(11, $report['pings']->first()['employee_id']);
    }

    public function test_location_history_query_applies_master_data_filters(): void
    {
        $report = app(UserLocationHistoryQuery::class)->build([
            'date_from' => now()->toDateString(),
            'date_to' => now()->toDateString(),
            'sector_id' => $this->farmSector->id,
        ]);
        $this->assertSame(2, $report['kpis']['total']);

        $report = app(UserLocationHistoryQuery::class)->build([
            'date_from' => now()->toDateString(),
            'date_to' => now()->toDateString(),
            'department_id' => $this->hatcheryDept->id,
            'device_id' => 'android-13',
        ]);
        $this->assertSame(1, $report['kpis']['total']);
        $this->assertSame('HQ office', $report['pings']->first()['address']);
    }

    public function test_matching_employee_ids_resolve_erp_employee_id_when_pin_missing(): void
    {
        ErpEmployee::query()->create([
            'erp_employee_id' => 9004,
            'pin' => null,
            'name' => 'No Pin',
            'sector_id' => $this->hqSector->id,
            'department_id' => $this->hatcheryDept->id,
            'designation_id' => $this->managerDesignation->id,
        ]);

        $ids = app(GeoMasterDataFilterService::class)->matchingEmployeeIds([
            'sector_id' => $this->hqSector->id,
        ]);

        $this->assertContains(13, $ids);
        $this->assertContains(9004, $ids);
        $this->assertNotContains(11, $ids);
    }

    public function test_geo_tracking_page_renders_master_data_filters_and_filters_rows(): void
    {
        $user = $this->superAdmin();

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->assertOk()
            ->assertSee('All sectors')
            ->assertSee('Farm Sector')
            ->assertSee('HQ Sector')
            ->assertSee('Feed Dept')
            ->assertSee('Manager')
            ->assertSee('android-11')
            ->assertSee('Rakib')
            ->assertSee('Tanvir');

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->set('sector_id', $this->farmSector->id)
            ->call('applyFilters')
            ->assertSee('Rakib')
            ->assertSee('Sabbir')
            ->assertDontSee('HQ office')
            ->assertDontSee('android-13');
    }

    public function test_geo_tracking_page_designation_list_narrows_by_department(): void
    {
        $user = $this->superAdmin();

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->set('department_id', $this->feedDept->id)
            ->call('applyFilters')
            ->assertSee('Manager')
            ->assertSee('Operator')
            ->assertDontSee('Tanvir');

        // Changing the department resets the designation selection
        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->set('designation_id', $this->managerDesignation->id)
            ->set('department_id', $this->hatcheryDept->id)
            ->call('applyFilters')
            ->assertSet('designation_id', 0)
            ->assertSee('Tanvir');
    }

    public function test_geo_tracking_page_employee_combobox_narrows_to_master_data(): void
    {
        $user = $this->superAdmin();

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->set('department_id', $this->feedDept->id)
            ->call('applyFilters')
            ->assertSee('Rakib (PIN 11)')
            ->assertSee('Sabbir (PIN 12)')
            ->assertDontSee('Tanvir (PIN 13)');
    }

    public function test_location_history_page_filters_by_master_data(): void
    {
        $user = $this->superAdmin();

        Livewire::actingAs($user)
            ->test(UserLocationHistoryPage::class)
            ->assertOk()
            ->assertSee('All sectors')
            ->assertSee('Farm Sector')
            ->assertSee('android-11');

        Livewire::actingAs($user)
            ->test(UserLocationHistoryPage::class)
            ->set('sector_id', $this->farmSector->id)
            ->call('applyFilters')
            ->assertSee('Rakib')
            ->assertSee('Sabbir')
            ->assertDontSee('Tanvir')
            ->assertDontSee('HQ office');
    }

    public function test_location_history_grid_document_carries_master_data_filters(): void
    {
        $user = $this->superAdmin();

        $this->actingAs($user)
            ->get(route('reports.location-history.grid', [
                'date_from' => now()->toDateString(),
                'date_to' => now()->toDateString(),
                'sector_id' => $this->farmSector->id,
            ]))
            ->assertOk()
            ->assertSee('Location History')
            ->assertSee('sector=Farm Sector')
            ->assertSee('Rakib')
            ->assertSee('Sabbir')
            ->assertDontSee('Tanvir');

        $this->actingAs($user)
            ->get(route('reports.location-history.grid', [
                'date_from' => now()->toDateString(),
                'date_to' => now()->toDateString(),
                'department_id' => $this->hatcheryDept->id,
            ]))
            ->assertOk()
            ->assertSee('department=Hatchery Dept')
            ->assertSee('Tanvir')
            ->assertDontSee('Rakib');
    }

    public function test_employee_options_narrow_to_selected_device(): void
    {
        $options = app(ReportEmployeeOptions::class)->all([], [
            'device_id' => 'android-11',
        ]);

        $this->assertCount(1, $options);
        $this->assertSame(11, $options[0]['id']);
        $this->assertSame('Rakib', $options[0]['name']);
    }

    public function test_employee_combobox_narrows_when_device_selected(): void
    {
        $user = $this->superAdmin();

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->call('selectDevice', 'android-11', 'android-11')
            ->assertSet('device_id', 'android-11')
            ->assertSet('device_search', 'android-11')
            ->assertSee('Rakib (PIN 11)')
            ->assertSet('employeeOptions', fn (array $options) => count($options) === 1 && $options[0]['id'] === 11 && $options[0]['name'] === 'Rakib');
    }

    public function test_select_and_clear_sector_actions(): void
    {
        $user = $this->superAdmin();

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->call('selectSector', $this->farmSector->id, 'Farm Sector')
            ->assertSet('sector_id', $this->farmSector->id)
            ->assertSet('sector_search', 'Farm Sector')
            ->assertSee('Rakib')
            ->assertSee('Sabbir')
            ->assertDontSee('HQ office')
            ->call('clearSector')
            ->assertSet('sector_id', 0)
            ->assertSet('sector_search', '')
            ->assertSee('HQ office');
    }

    public function test_select_department_resets_designation_and_search(): void
    {
        $user = $this->superAdmin();

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->call('selectDesignation', $this->managerDesignation->id, 'Manager')
            ->assertSet('designation_id', $this->managerDesignation->id)
            ->assertSet('designation_search', 'Manager')
            ->call('selectDepartment', $this->hatcheryDept->id, 'Hatchery Dept')
            ->assertSet('department_id', $this->hatcheryDept->id)
            ->assertSet('designation_id', 0)
            ->assertSet('designation_search', '');
    }

    public function test_typable_comboboxes_render_on_both_pages(): void
    {
        $user = $this->superAdmin();

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->assertOk()
            ->assertSee('All sectors — search name')
            ->assertSee('All departments — search name')
            ->assertSee('All designations — search name')
            ->assertSee('All devices — search id')
            ->assertSee('selectSector(')
            ->assertSee('selectDevice(');

        Livewire::actingAs($user)
            ->test(UserLocationHistoryPage::class)
            ->assertOk()
            ->assertSee('All sectors — search name')
            ->assertSee('All departments — search name')
            ->assertSee('All designations — search name')
            ->assertSee('All devices — search id')
            ->assertSee('selectSector(')
            ->assertSee('selectDevice(');
    }

    public function test_master_data_change_clears_employee_selection_outside_narrowed_list(): void
    {
        $user = $this->superAdmin();

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->call('selectEmployee', 13, 'Tanvir (PIN 13)')
            ->assertSet('employee_id', 13)
            ->call('selectSector', $this->farmSector->id, 'Farm Sector')
            ->assertSet('employee_id', 0)
            ->assertSet('employee_search', '')
            ->assertSet('employee_label', '')
            ->assertSee('Rakib (PIN 11)')
            ->assertSet(
                'employeeOptions',
                fn (array $options) => ! collect($options)->contains(fn ($option) => $option['id'] === 13)
            );
    }

    public function test_master_data_change_keeps_employee_selection_still_in_scope(): void
    {
        $user = $this->superAdmin();

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->call('selectEmployee', 11, 'Rakib (PIN 11)')
            ->call('selectSector', $this->farmSector->id, 'Farm Sector')
            ->assertSet('employee_id', 11)
            ->assertSet('employee_search', 'Rakib (PIN 11)');
    }

    public function test_master_data_change_clears_device_selection_no_longer_offered(): void
    {
        $user = $this->superAdmin();

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->call('selectDevice', 'android-13', 'android-13')
            ->assertSet('device_id', 'android-13')
            ->call('selectSector', $this->farmSector->id, 'Farm Sector')
            ->assertSet('device_id', '')
            ->assertSet('device_search', '');
    }

    public function test_employee_combobox_shows_empty_state_when_master_data_matches_nothing(): void
    {
        $user = $this->superAdmin();

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->call('selectDesignation', 999, 'Ghost Designation')
            ->assertSee('No employees match the current filters.');
    }

    public function test_active_filter_chip_renders_and_clears_single_filter(): void
    {
        $user = $this->superAdmin();

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->call('selectSector', $this->farmSector->id, 'Farm Sector')
            ->call('selectDepartment', $this->feedDept->id, 'Feed Dept')
            ->assertSee('Sector: Farm Sector')
            ->assertSee('Department: Feed Dept')
            ->call('clearFilter', 'sector')
            ->assertSet('sector_id', 0)
            ->assertSet('sector_search', '')
            ->assertSet('department_id', $this->feedDept->id)
            ->assertDontSee('Sector: Farm Sector')
            ->assertSee('Department: Feed Dept');
    }

    public function test_clear_filters_resets_everything_to_defaults(): void
    {
        $user = $this->superAdmin();

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->call('selectSector', $this->farmSector->id, 'Farm Sector')
            ->call('selectDevice', 'android-11', 'android-11')
            ->call('selectEmployee', 11, 'Rakib (PIN 11)')
            ->set('max_accuracy_m', '25')
            ->set('date_from', '2020-01-01')
            ->call('clearFilters')
            ->assertSet('sector_id', 0)
            ->assertSet('sector_search', '')
            ->assertSet('device_id', '')
            ->assertSet('device_search', '')
            ->assertSet('employee_id', 0)
            ->assertSet('employee_search', '')
            ->assertSet('max_accuracy_m', '')
            ->assertSet('date_from', now()->subDays(13)->toDateString())
            ->assertSet('date_to', now()->toDateString());
    }

    public function test_location_history_time_chip_clears_with_clear_filter(): void
    {
        $user = $this->superAdmin();

        Livewire::actingAs($user)
            ->test(UserLocationHistoryPage::class)
            ->set('time_from', '09:00')
            ->set('time_to', '17:00')
            ->assertSee('Time: 09:00 – 17:00')
            ->call('clearFilter', 'time')
            ->assertSet('time_from', '')
            ->assertSet('time_to', '')
            ->assertDontSee('Time: 09:00 – 17:00');
    }

    public function test_location_history_clear_filters_resets_extras_and_dates(): void
    {
        $user = $this->superAdmin();

        Livewire::actingAs($user)
            ->test(UserLocationHistoryPage::class)
            ->set('source', 'background')
            ->set('max_accuracy_m', '40')
            ->set('q', 'Dhaka')
            ->call('clearFilters')
            ->assertSet('source', 'all')
            ->assertSet('max_accuracy_m', '')
            ->assertSet('q', '')
            ->assertSet('date_from', now()->toDateString())
            ->assertSet('date_to', now()->toDateString());
    }
}
