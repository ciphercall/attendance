<?php

namespace Tests\Feature;

use App\Livewire\Reports\MarketingFarmVisitsReportPage;
use App\Livewire\Reports\MarketingFarmsReportPage;
use App\Models\Marketing\MktFarmSurvey;
use App\Models\Marketing\MktParty;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ExpandRowRenderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_farm_row_expansion_renders_the_quick_detail_component(): void
    {
        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $this->actingAs($user);

        $farm = MktParty::query()->create([
            'party_type' => 'farm',
            'name' => 'Expand Farm',
            'visit_type' => 'model_farm',
            'farm_type' => 'broiler',
            'phone' => '01710000999',
            'status' => 'active',
        ]);

        $component = Livewire::test(MarketingFarmsReportPage::class);
        $component->assertOk();

        $html = $component->call('toggleRow', $farm->id)->html();

        $this->assertStringContainsString('Open full detail', $html);
        $this->assertStringContainsString('Model farm', $html);
    }

    public function test_farm_visit_row_expansion_renders_the_quick_detail_component(): void
    {
        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $this->actingAs($user);

        $farm = MktParty::query()->create([
            'party_type' => 'farm',
            'name' => 'Expand Visit Farm',
            'visit_type' => 'other_farm',
            'status' => 'active',
        ]);

        $survey = MktFarmSurvey::query()->create([
            'party_id' => $farm->id,
            'employee_id' => 7,
            'survey_date' => now()->toDateString(),
            'survey_type' => 'poultry',
            'farm_type' => 'layer',
            'status' => 'completed',
        ]);

        $component = Livewire::test(MarketingFarmVisitsReportPage::class);
        $component->assertOk();

        $html = $component->call('toggleRow', $survey->id)->html();

        $this->assertStringContainsString('Open full detail', $html);
        $this->assertStringContainsString('Other farm', $html);
    }
}
