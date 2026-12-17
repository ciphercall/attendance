<?php

namespace Tests\Feature;

use App\Livewire\Admin\UsersPage;
use App\Models\ErpSector;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminUsersPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_manager_can_create_user_with_roles_sectors_and_flags(): void
    {
        $manager = $this->manager();
        $this->createRolePair('Sector Viewer');
        $sector = ErpSector::query()->create(['id' => 7, 'name' => 'Sector 7']);
        $webRole = Role::query()->where('name', 'Sector Viewer')->where('guard_name', 'web')->firstOrFail();

        Livewire::actingAs($manager)
            ->test(UsersPage::class)
            ->set('name', 'Sector Lead')
            ->set('email', 'lead@example.com')
            ->set('password', 'secret123')
            ->set('roleIds', [$webRole->id])
            ->set('sectorIds', [$sector->id])
            ->set('is_admin', true)
            ->call('save');

        $user = User::query()->where('email', 'lead@example.com')->firstOrFail();

        $this->assertTrue($user->hasRole('Sector Viewer', 'web'));
        $this->assertTrue($user->hasRole('Sector Viewer', 'api'));
        $this->assertTrue((bool) $user->is_admin);
        $this->assertSame([7], $user->managedSectors()->pluck('sector_id')->all());
    }

    public function test_manager_can_edit_user_access_fields(): void
    {
        $manager = $this->manager();
        $this->createRolePair('First Role');
        $this->createRolePair('Second Role');
        $sectorA = ErpSector::query()->create(['id' => 10, 'name' => 'Sector A']);
        $sectorB = ErpSector::query()->create(['id' => 11, 'name' => 'Sector B']);

        $target = User::factory()->create([
            'name' => 'Old Name',
            'email' => 'target@example.com',
        ]);
        $target->assignRole(Role::query()->where('name', 'First Role')->where('guard_name', 'web')->firstOrFail());
        $target->managedSectors()->create(['sector_id' => $sectorA->id]);
        $oldHash = $target->password;

        $secondRole = Role::query()->where('name', 'Second Role')->where('guard_name', 'web')->firstOrFail();

        Livewire::actingAs($manager)
            ->test(UsersPage::class)
            ->call('edit', $target->id)
            ->assertSet('editingId', $target->id)
            ->assertSet('edit_roleIds', function ($ids) use ($target) {
                return $ids === $target->roles->where('guard_name', 'web')->pluck('id')->all();
            })
            ->set('edit_name', 'New Name')
            ->set('edit_email', 'new-email@example.com')
            ->set('edit_roleIds', [$secondRole->id])
            ->set('edit_sectorIds', [$sectorB->id])
            ->set('edit_is_admin', true)
            ->set('edit_erp_user_id', '88')
            ->set('edit_employee_id', '42')
            ->call('update');

        $target->refresh();

        $this->assertSame('New Name', $target->name);
        $this->assertSame('new-email@example.com', $target->email);
        $this->assertSame($oldHash, $target->password);
        $this->assertTrue($target->hasRole('Second Role', 'web'));
        $this->assertTrue($target->hasRole('Second Role', 'api'));
        $this->assertFalse($target->hasRole('First Role', 'web'));
        $this->assertTrue((bool) $target->is_admin);
        $this->assertSame(88, (int) $target->erp_user_id);
        $this->assertSame(42, (int) $target->employee_id);
        $this->assertSame([11], $target->managedSectors()->pluck('sector_id')->all());
    }

    public function test_edit_updates_password_only_when_filled(): void
    {
        $manager = $this->manager();
        $target = User::factory()->create();

        Livewire::actingAs($manager)
            ->test(UsersPage::class)
            ->call('edit', $target->id)
            ->set('edit_password', 'newpass9')
            ->call('update');

        $this->assertTrue(Hash::check('newpass9', $target->fresh()->password));
    }

    public function test_super_admin_cannot_be_deleted_or_deactivated(): void
    {
        $manager = $this->manager();
        $target = User::factory()->create(['is_super_admin' => true, 'status' => true]);

        Livewire::actingAs($manager)
            ->test(UsersPage::class)
            ->call('remove', $target->id)
            ->call('toggleStatus', $target->id);

        $this->assertTrue((bool) $target->fresh()->status);
        $this->assertDatabaseHas('users', ['id' => $target->id]);
    }

    public function test_user_cannot_strip_own_super_admin_flag(): void
    {
        $manager = $this->manager();
        $manager->update(['is_super_admin' => true]);

        Livewire::actingAs($manager)
            ->test(UsersPage::class)
            ->call('edit', $manager->id)
            ->set('edit_is_super_admin', false)
            ->call('update')
            ->assertHasErrors(['edit_is_super_admin']);

        $this->assertTrue($manager->fresh()->is_super_admin);
    }

    public function test_user_without_permissions_is_blocked(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('admin.users'))->assertForbidden();

        try {
            Livewire::actingAs($user)
                ->test(UsersPage::class)
                ->set('name', 'Nope')
                ->set('email', 'nope@example.com')
                ->set('password', 'secret123')
                ->call('save');
        } catch (AuthorizationException) {
            // bubbled through the testable request
        }

        $this->assertDatabaseMissing('users', ['email' => 'nope@example.com']);
    }

    private function manager(): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(['admin.users.manage', 'admin.users.view']);

        return $user;
    }

    private function createRolePair(string $name): void
    {
        foreach (['web', 'api'] as $guard) {
            Role::query()->firstOrCreate(['name' => $name, 'guard_name' => $guard]);
        }
    }
}
