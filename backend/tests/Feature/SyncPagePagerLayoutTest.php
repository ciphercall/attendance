<?php

namespace Tests\Feature;

use App\Livewire\Devices\DeviceUserSyncPage;
use App\Models\ErpEmployee;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SyncPagePagerLayoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_employee_list_uses_the_compact_project_pager(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $this->actingAs($user);

        // Enough rows to paginate, which is what blew the card out.
        for ($i = 1; $i <= 60; $i++) {
            ErpEmployee::query()->create([
                'erp_employee_id' => 5000 + $i,
                'emp_id' => (string) (5000 + $i),
                'pin' => (string) (5000 + $i),
                'name' => 'Employee '.$i,
                'sector_id' => 1,
            ]);
        }

        $html = Livewire::test(DeviceUserSyncPage::class)->html();

        $this->assertStringContainsString('zk-pager', $html, 'The compact project pager must be used.');
        $this->assertStringNotContainsString(
            'fi-pagination',
            $html,
            'The default Laravel paginator renders dozens of page buttons and breaks the card layout.'
        );
        // The default paginator emits a "Showing 1 to 20 of N results" block.
        $this->assertStringNotContainsString('Showing', $html);
    }
}
