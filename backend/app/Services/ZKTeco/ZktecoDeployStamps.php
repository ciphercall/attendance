<?php

namespace App\Services\ZKTeco;

class ZktecoDeployStamps
{
    public const BACKEND_FILE = '.zkteco-backend-sha';

    public const FRONTEND_FILE = '.zkteco-frontend-sha';

    public const APPLY_FILE = '.zkteco-auto-update-sha';

    /**
     * @return array{
     *     backend_short: string|null,
     *     frontend_short: string|null,
     *     backend_label: string,
     *     frontend_label: string,
     *     mismatch: bool
     * }
     */
    public function snapshot(): array
    {
        $backend = $this->read(self::BACKEND_FILE) ?? $this->read(self::APPLY_FILE);
        $frontend = $this->read(self::FRONTEND_FILE);

        return [
            'backend_short' => $backend,
            'frontend_short' => $frontend,
            'backend_label' => $backend === null
                ? 'Backend: waiting for GitHub apply'
                : 'Backend '.$backend,
            'frontend_label' => $frontend === null
                ? 'Frontend: waiting for GitHub apply'
                : 'Frontend '.$frontend,
            'mismatch' => $backend !== null && $frontend !== null && $backend !== $frontend,
        ];
    }

    private function read(string $relative): ?string
    {
        $path = base_path($relative);
        if (! is_readable($path)) {
            return null;
        }

        $raw = strtolower(preg_replace('/[^0-9a-f]/', '', (string) file_get_contents($path)) ?? '');
        if (strlen($raw) < 7) {
            return null;
        }

        return substr($raw, 0, 7);
    }
}
