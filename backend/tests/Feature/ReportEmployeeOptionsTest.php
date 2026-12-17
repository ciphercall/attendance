<?php

namespace Tests\Feature;

use App\Livewire\Reports\GeoTrackingReportPage;
use App\Models\ErpEmployee;
use App\Models\MobileLocationPing;
use App\Models\User;
use App\Services\Reports\ReportEmployeeOptions;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ReportEmployeeOptionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_employee_with_null_pin_is_listed_by_erp_employee_id(): void
    {
        ErpEmployee::query()->create([
            'erp_employee_id' => 9,
            'pin' => null,
            'name' => 'Sujata Ali',
            'emp_id' => 'emp-108',
        ]);

        $options = app(ReportEmployeeOptions::class)->all();
        $option = collect($options)->firstWhere('id', 9);

        $this->assertNotNull($option);
        $this->assertSame('Sujata Ali', $option['name']);
        $this->assertStringContainsString('sujata', $option['search']);
    }

    public function test_extra_pin_resolves_name_via_erp_employee_id_match(): void
    {
        ErpEmployee::query()->create([
            'erp_employee_id' => 9,
            'pin' => 500,
            'name' => 'Sujata Ali',
        ]);

        $options = app(ReportEmployeeOptions::class)->all([9]);
        $option = collect($options)->firstWhere('id', 9);

        $this->assertNotNull($option);
        $this->assertSame('Sujata Ali', $option['name']);
    }

    public function test_unknown_extra_pin_falls_back_to_generic_label(): void
    {
        $options = app(ReportEmployeeOptions::class)->all([777]);
        $option = collect($options)->firstWhere('id', 777);

        $this->assertNotNull($option);
        $this->assertSame('Employee #777', $option['name']);
        $this->assertStringContainsString('777', $option['search']);
    }

    public function test_all_master_rows_are_returned(): void
    {
        foreach (range(1, 5) as $id) {
            ErpEmployee::query()->create([
                'erp_employee_id' => $id,
                'pin' => $id === 5 ? null : $id,
                'name' => "Employee {$id}",
            ]);
        }

        $options = app(ReportEmployeeOptions::class)->all();

        $this->assertCount(5, $options);
        $this->assertSame([1, 2, 3, 4, 5], collect($options)->pluck('id')->sort()->values()->all());
    }

    public function test_geo_page_dropdown_includes_employee_with_only_pings(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        MobileLocationPing::query()->create([
            'employee_id' => 4242,
            'lat' => 23.81,
            'lng' => 90.41,
            'captured_at' => now()->subDays(5),
            'source' => 'foreground',
        ]);

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->assertSet(
                'employeeOptions',
                fn ($options) => collect($options)->contains(fn ($o) => $o['id'] === 4242 && $o['name'] === 'Employee #4242')
            )
            ->call('selectEmployee', 4242, 'Employee #4242 (PIN 4242)')
            ->assertSet('employee_id', 4242);
    }

    public function test_geo_page_dropdown_shows_real_name_for_pinless_master_row(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        ErpEmployee::query()->create([
            'erp_employee_id' => 9,
            'pin' => null,
            'name' => 'Sujata Ali',
            'emp_id' => 'emp-108',
        ]);

        MobileLocationPing::query()->create([
            'employee_id' => 9,
            'lat' => 23.81,
            'lng' => 90.41,
            'captured_at' => now(),
            'source' => 'foreground',
        ]);

        Livewire::actingAs($user)
            ->test(GeoTrackingReportPage::class)
            ->assertSet(
                'employeeOptions',
                fn ($options) => collect($options)->contains(
                    fn ($o) => $o['id'] === 9 && $o['name'] === 'Sujata Ali' && str_contains($o['search'], 'sujata')
                )
            )
            ->call('selectEmployee', 9, 'Sujata Ali (PIN 9)')
            ->assertSet('employee_id', 9);
    }
}
