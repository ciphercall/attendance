<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ZktecoDuTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_guest_get_to_du_redirects_to_login(): void
    {
        $this->get('/zkteco-du.php')->assertRedirect('/login');
    }

    public function test_guest_post_to_du_redirects_to_login(): void
    {
        $this->post('/zkteco-du.php')->assertRedirect('/login');
    }

    public function test_user_without_maintenance_permission_cannot_open_du(): void
    {
        $user = User::factory()->create();
        $role = Role::query()->create(['name' => 'Dashboard Viewer Only Du', 'guard_name' => 'web']);
        $role->givePermissionTo('zkteco.dashboard.view');
        $user->assignRole($role);

        $this->actingAs($user)
            ->get('/zkteco-du.php')
            ->assertForbidden();
    }

    public function test_super_admin_get_shows_upload_form(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole(Role::findByName('Super Admin', 'web'));

        $this->actingAs($user)
            ->get('/zkteco-du.php')
            ->assertOk()
            ->assertSee('ZKTeco dump upload')
            ->assertSee('PostgreSQL custom-format dump')
            ->assertSee('run_recovery', false)
            ->assertSee('Upload &amp; recover', false)
            ->assertSee('512 MB');
    }

    public function test_super_admin_post_starts_background_recovery_spawn(): void
    {
        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole(Role::findByName('Super Admin', 'web'));

        $spawnedPath = null;
        $this->app->instance('zkteco.du.spawn', function (string $dumpPath) use (&$spawnedPath) {
            $spawnedPath = $dumpPath;

            return true;
        });

        $dump = UploadedFile::fake()->createWithContent('zkteco-latest.dump', 'PGDMP-test');

        $this->actingAs($user)
            ->from('/zkteco-du.php')
            ->post('/zkteco-du.php', [
                'run_recovery' => '1',
                'dump' => $dump,
            ])
            ->assertOk()
            ->assertSee('Recovery started in background', false);

        $this->assertNotNull($spawnedPath);
        $this->assertStringContainsString('zkteco-recovery-', basename((string) $spawnedPath));
        $this->assertFileExists($spawnedPath);
    }
}
