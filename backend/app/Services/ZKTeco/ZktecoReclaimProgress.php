<?php

namespace App\Services\ZKTeco;

use Illuminate\Support\Facades\Cache;

class ZktecoReclaimProgress
{
    public const CACHE_KEY = 'zkteco.reclaim.progress';

    public const TTL_SECONDS = 21600;

    /** @var array<string, string> */
    public const STAGE_LABELS = [
        'idle' => 'Disk reclaim idle',
        'starting' => 'Starting VACUUM FULL',
        'waiting_lock' => 'Waiting for exclusive lock (up to 30s)',
        'done' => 'VACUUM FULL completed',
        'failed' => 'VACUUM FULL failed',
    ];

    /**
     * @param  array<string, mixed>  $extra
     */
    public function put(string $stage, array $extra = []): void
    {
        $now = now()->toIso8601String();
        $state = in_array($stage, ['starting'], true) ? [] : ($this->raw() ?? []);
        $state['stage'] = $stage;
        $state['message'] = (string) ($extra['message'] ?? (self::STAGE_LABELS[$stage] ?? $stage));
        $state['error'] = $stage === 'failed' ? (string) ($extra['error'] ?? $state['message']) : null;
        $state['started_at'] = $state['started_at'] ?? $now;
        if ($stage === 'starting') {
            $state['started_at'] = $now;
        }
        $state['updated_at'] = $now;
        foreach (['before_raw_bytes', 'after_raw_bytes', 'before_db_bytes', 'after_db_bytes'] as $key) {
            if (array_key_exists($key, $extra)) {
                $state[$key] = $extra[$key];
            }
        }
        Cache::put(self::CACHE_KEY, $state, self::TTL_SECONDS);
    }

    public function isActive(): bool
    {
        $stage = (string) (($this->raw() ?? [])['stage'] ?? 'idle');

        return in_array($stage, ['starting', 'waiting_lock'], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $state = $this->raw();
        if ($state === null) {
            return $this->idleSnapshot();
        }

        $stage = (string) ($state['stage'] ?? 'idle');
        if ($stage === '' || $stage === 'idle') {
            return $this->idleSnapshot();
        }

        $beforeRaw = (int) ($state['before_raw_bytes'] ?? 0);
        $afterRaw = array_key_exists('after_raw_bytes', $state) && $state['after_raw_bytes'] !== null
            ? (int) $state['after_raw_bytes']
            : null;
        $beforeDb = (int) ($state['before_db_bytes'] ?? 0);
        $afterDb = array_key_exists('after_db_bytes', $state) && $state['after_db_bytes'] !== null
            ? (int) $state['after_db_bytes']
            : null;

        return [
            'stage' => $stage,
            'stage_label' => self::STAGE_LABELS[$stage] ?? $stage,
            'message' => (string) ($state['message'] ?? (self::STAGE_LABELS[$stage] ?? $stage)),
            'error' => $stage === 'failed' ? (string) ($state['error'] ?? $state['message'] ?? '') : null,
            'before_raw_bytes' => $beforeRaw,
            'after_raw_bytes' => $afterRaw,
            'before_db_bytes' => $beforeDb,
            'after_db_bytes' => $afterDb,
            'started_at' => $state['started_at'] ?? null,
            'updated_at' => $state['updated_at'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function raw(): ?array
    {
        $state = Cache::get(self::CACHE_KEY);

        return is_array($state) ? $state : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function idleSnapshot(): array
    {
        return [
            'stage' => 'idle',
            'stage_label' => self::STAGE_LABELS['idle'],
            'message' => self::STAGE_LABELS['idle'],
            'error' => null,
            'before_raw_bytes' => 0,
            'after_raw_bytes' => null,
            'before_db_bytes' => 0,
            'after_db_bytes' => null,
            'started_at' => null,
            'updated_at' => null,
        ];
    }
}
