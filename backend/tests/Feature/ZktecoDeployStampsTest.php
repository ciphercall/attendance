<?php

namespace Tests\Feature;

use App\Livewire\Zkteco\ZktecoDashboardPage;
use App\Models\User;
use App\Services\ZKTeco\ZktecoDeployStamps;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ZktecoDeployStampsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string|false> */
    private array $stampBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->backupStamps();
        $this->clearStamps();
    }

    protected function tearDown(): void
    {
        $this->restoreStamps();
        parent::tearDown();
    }

    public function test_footer_shows_backend_and_frontend_shas(): void
    {
        file_put_contents(base_path(ZktecoDeployStamps::BACKEND_FILE), "bada55c0ffee1234567890abcdef\n");
        file_put_contents(base_path(ZktecoDeployStamps::FRONTEND_FILE), "bada55c0ffee1234567890abcdef\n");

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole(Role::findByName('Super Admin', 'web'));

        $this->actingAs($user)
            ->get('/zkteco/dashboard')
            ->assertOk()
            ->assertSee('Backend bada55c')
            ->assertSee('Frontend bada55c')
            ->assertDontSee('Backend and frontend SHAs do not match');
    }

    public function test_footer_shows_waiting_when_frontend_stamp_missing(): void
    {
        file_put_contents(base_path(ZktecoDeployStamps::BACKEND_FILE), "c0ffee1234567890abcdefbada55\n");

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole(Role::findByName('Super Admin', 'web'));

        $this->actingAs($user)
            ->get('/zkteco/dashboard')
            ->assertOk()
            ->assertSee('Backend c0ffee1')
            ->assertSee('Frontend: waiting for GitHub apply');
    }

    public function test_footer_warns_when_shas_differ(): void
    {
        file_put_contents(base_path(ZktecoDeployStamps::BACKEND_FILE), "aaaaaaa111111111111111111111111111111111\n");
        file_put_contents(base_path(ZktecoDeployStamps::FRONTEND_FILE), "bbbbbbb222222222222222222222222222222222\n");

        $user = User::factory()->create([
            'is_super_admin' => true,
            'is_admin' => true,
        ]);
        $user->assignRole(Role::findByName('Super Admin', 'web'));

        Livewire::actingAs($user)
            ->test(ZktecoDashboardPage::class)
            ->set('maintenancePanelOpen', true)
            ->assertSee('Run daily prune')
            ->assertDontSee('Purge stored bodies');

        $this->actingAs($user)
            ->get('/zkteco/dashboard')
            ->assertOk()
            ->assertSee('Backend aaaaaaa')
            ->assertSee('Frontend bbbbbbb')
            ->assertSee('Backend and frontend SHAs do not match');
    }

    public function test_backend_falls_back_to_apply_stamp(): void
    {
        file_put_contents(base_path(ZktecoDeployStamps::APPLY_FILE), "65e3081a7c986db7f3d0fa4f38f702174d7ad5cb\n");

        $snap = app(ZktecoDeployStamps::class)->snapshot();

        $this->assertSame('65e3081', $snap['backend_short']);
        $this->assertNull($snap['frontend_short']);
        $this->assertSame('Backend 65e3081', $snap['backend_label']);
        $this->assertSame('Frontend: waiting for GitHub apply', $snap['frontend_label']);
    }

    private function backupStamps(): void
    {
        foreach ([
            ZktecoDeployStamps::BACKEND_FILE,
            ZktecoDeployStamps::FRONTEND_FILE,
            ZktecoDeployStamps::APPLY_FILE,
        ] as $relative) {
            $path = base_path($relative);
            $this->stampBackup[$relative] = is_file($path) ? file_get_contents($path) : false;
        }
    }

    private function clearStamps(): void
    {
        foreach (array_keys($this->stampBackup) as $relative) {
            $path = base_path($relative);
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function restoreStamps(): void
    {
        foreach ($this->stampBackup as $relative => $contents) {
            $path = base_path($relative);
            if ($contents === false) {
                if (is_file($path)) {
                    unlink($path);
                }
            } else {
                file_put_contents($path, $contents);
            }
        }
    }
}
