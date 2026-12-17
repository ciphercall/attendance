<?php

namespace Tests\Unit;

use App\Services\ZKTeco\ZktecoDeployStamps;
use App\Services\ZKTeco\ZktecoFpmOpcacheDeployReset;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ZktecoFpmOpcacheDeployResetTest extends TestCase
{
    protected function tearDown(): void
    {
        $marker = storage_path('app/'.ZktecoFpmOpcacheDeployReset::MARKER_RELATIVE);
        if (is_file($marker)) {
            @unlink($marker);
        }
        parent::tearDown();
    }

    public function test_maybe_reset_skips_when_marker_matches_sha(): void
    {
        config(['zkteco.opcache_reset_on_deploy_sha' => true]);

        $stamps = $this->createMock(ZktecoDeployStamps::class);
        $stamps->method('snapshot')->willReturn([
            'backend_short' => 'abc1234',
            'frontend_short' => 'abc1234',
            'backend_label' => 'Backend abc1234',
            'frontend_label' => 'Frontend abc1234',
            'mismatch' => false,
        ]);

        $marker = storage_path('app/'.ZktecoFpmOpcacheDeployReset::MARKER_RELATIVE);
        File::ensureDirectoryExists(dirname($marker));
        file_put_contents($marker, "abc1234\n");

        $service = new ZktecoFpmOpcacheDeployReset($stamps);
        $this->assertFalse($service->maybeReset());
    }

    public function test_maybe_reset_writes_marker_when_sha_changes(): void
    {
        if (! function_exists('opcache_reset')) {
            $this->markTestSkipped('opcache_reset not available in this PHP build');
        }

        config(['zkteco.opcache_reset_on_deploy_sha' => true]);

        $stamps = $this->createMock(ZktecoDeployStamps::class);
        $stamps->method('snapshot')->willReturn([
            'backend_short' => 'deadbee',
            'frontend_short' => 'deadbee',
            'backend_label' => 'Backend deadbee',
            'frontend_label' => 'Frontend deadbee',
            'mismatch' => false,
        ]);

        $marker = storage_path('app/'.ZktecoFpmOpcacheDeployReset::MARKER_RELATIVE);
        File::ensureDirectoryExists(dirname($marker));
        file_put_contents($marker, "oldsha1\n");

        $service = new ZktecoFpmOpcacheDeployReset($stamps);
        $service->maybeReset();

        $this->assertSame(
            'deadbee',
            strtolower(preg_replace('/[^0-9a-f]/', '', (string) file_get_contents($marker)) ?? '')
        );
    }

    public function test_maybe_reset_disabled_by_config(): void
    {
        config(['zkteco.opcache_reset_on_deploy_sha' => false]);

        $stamps = $this->createMock(ZktecoDeployStamps::class);
        $stamps->expects($this->never())->method('snapshot');

        $service = new ZktecoFpmOpcacheDeployReset($stamps);
        $this->assertFalse($service->maybeReset());
    }
}
