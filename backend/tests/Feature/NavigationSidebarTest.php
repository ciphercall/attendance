<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NavigationSidebarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_sidebar_shows_field_operations_and_insights_sections(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole('Super Admin');

        $response = $this->actingAs($user)
            ->get(route('reports.hub'))
            ->assertOk()
            ->assertSee('Field Operations')
            ->assertSee('Insights')
            ->assertSee('Market Visits')
            ->assertSee('Dealer Visits')
            ->assertSee('Farm Visits');

        $html = $response->getContent();
        $insightsPos = strpos($html, 'Insights');
        $fieldPos = strpos($html, 'Field Operations');
        $this->assertNotFalse($fieldPos);
        $this->assertNotFalse($insightsPos);
        $this->assertLessThan($insightsPos, $fieldPos, 'Field Operations should appear above Insights');
    }
}
