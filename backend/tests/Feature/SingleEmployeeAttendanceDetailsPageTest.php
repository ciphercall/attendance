<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SingleEmployeeAttendanceDetailsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (new PermissionSeeder())->run();
    }

    public function test_team_attendance_details_page_loads_with_permission(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => false,
            'is_admin' => false,
        ]);

        $role = Role::query()->create([
            'name' => 'Attendance Viewer',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo('attendance.employee_details.view');
        $user->assignRole($role);

        $this->actingAs($user)
            ->get('/machines-attendance/single-employee-attendance-details')
            ->assertOk()
            ->assertSee('Team Attendance Details');
    }

    public function test_team_attendance_details_page_requires_permission(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/machines-attendance/single-employee-attendance-details')
            ->assertForbidden();
    }
}
