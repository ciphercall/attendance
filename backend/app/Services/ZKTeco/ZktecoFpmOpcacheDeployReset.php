<?php

namespace App\Services\ZKTeco;

use Illuminate\Support\Facades\Log;

/**
 * php-fpm opcache (validate_timestamps=0) keeps old classes after GitHub rsync.
 * Footer SHA files update on disk; this resets opcache inside FPM when the SHA changes.
 */
class ZktecoFpmOpcacheDeployReset
{
    public const MARKER_RELATIVE = '.zkteco-fpm-opcache-sha';

    public function __construct(
        private ZktecoDeployStamps $stamps,
    ) {}

    /**
     * @return bool True when opcache_reset ran this call
     */
    public function maybeReset(): bool
    {
        if (! config('zkteco.opcache_reset_on_deploy_sha', true)) {
            return false;
        }

        if (! function_exists('opcache_reset')) {
            return false;
        }

        $sha = $this->stamps->snapshot()['backend_short'] ?? null;
        if ($sha === null || $sha === '') {
            return false;
        }

        $markerPath = storage_path('app/'.self::MARKER_RELATIVE);
        $previous = '';
        if (is_readable($markerPath)) {
            $raw = strtolower(preg_replace('/[^0-9a-f]/', '', (string) file_get_contents($markerPath)) ?? '');
            $previous = strlen($raw) >= 7 ? substr($raw, 0, 7) : '';
        }

        if ($previous === $sha) {
            return false;
        }

        $ok = @opcache_reset();
        $dir = dirname($markerPath);
        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents($markerPath, $sha.PHP_EOL);

        Log::info('ZKTeco FPM opcache_reset after deploy SHA change', [
            'sha' => $sha,
            'was' => $previous !== '' ? $previous : 'none',
            'reset' => (bool) $ok,
        ]);

        return (bool) $ok;
    }
}
