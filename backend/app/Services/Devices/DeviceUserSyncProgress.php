<?php

namespace App\Services\Devices;

use App\Support\SafeCache;

/**
 * Progress for a bulk device-user sync run.
 *
 * Mirrors the only existing progress system in this project
 * (`App\Services\ZKTeco\ZktecoPruneProgress`): a single cache record with
 * weighted stages, read by a `wire:poll` on the page.
 */
class DeviceUserSyncProgress
{
    public const CACHE_KEY = 'devices.sync.progress';

    public const TTL_SECONDS = 3600;

    /** @var array<string, array{weight: int, label: string}> */
    public const STAGES = [
        'idle' => ['weight' => 0, 'label' => 'Idle'],
        'queued' => ['weight' => 0, 'label' => 'Queued — waiting for a worker'],
        'resolve' => ['weight' => 10, 'label' => 'Resolving employees and devices'],
        'queue_users' => ['weight' => 60, 'label' => 'Queueing user records'],
        'queue_biometrics' => ['weight' => 20, 'label' => 'Queueing face and fingerprint templates'],
        'fan_out' => ['weight' => 10, 'label' => 'Propagating to matching devices'],
        'done' => ['weight' => 0, 'label' => 'Sync complete'],
        'aborted' => ['weight' => 0, 'label' => 'Sync stopped'],
    ];

    public function start(int $employeeCount = 0, int $deviceCount = 0, string $mode = 'selected'): void
    {
        $now = now()->toIso8601String();

        SafeCache::put(self::CACHE_KEY, [
            'stage' => 'queued',
            'mode' => $mode,
            'current' => 0,
            'total' => max(1, $employeeCount * $deviceCount),
            'queued' => 0,
            'failed' => 0,
            'skipped' => 0,
            'unreachable' => 0,
            'message' => self::STAGES['queued']['label'],
            'started_at' => $now,
            'updated_at' => $now,
            'abort_reason' => null,
        ], self::TTL_SECONDS);
    }

    public function stage(string $stage, int $current = 0, int $total = 0, ?string $message = null): void
    {
        $state = $this->raw() ?? [];
        $state['stage'] = $stage;
        $state['current'] = max(0, $current);
        $state['total'] = max(0, $total);
        $state['message'] = $message ?? (self::STAGES[$stage]['label'] ?? $stage);
        $state['started_at'] = $state['started_at'] ?? now()->toIso8601String();
        $state['updated_at'] = now()->toIso8601String();
        if ($stage !== 'aborted') {
            $state['abort_reason'] = null;
        }
        SafeCache::put(self::CACHE_KEY, $state, self::TTL_SECONDS);
    }

    public function advance(int $current, ?int $total = null, ?int $queued = null, ?int $failed = null, ?int $skipped = null, ?int $unreachable = null): void
    {
        $state = $this->raw();
        if ($state === null) {
            return;
        }

        $state['current'] = max(0, $current);
        if ($total !== null) {
            $state['total'] = max(0, $total);
        }
        if ($queued !== null) {
            $state['queued'] = max(0, $queued);
        }
        if ($failed !== null) {
            $state['failed'] = max(0, $failed);
        }
        if ($skipped !== null) {
            $state['skipped'] = max(0, $skipped);
        }
        if ($unreachable !== null) {
            $state['unreachable'] = max(0, $unreachable);
        }
        $state['updated_at'] = now()->toIso8601String();
        SafeCache::put(self::CACHE_KEY, $state, self::TTL_SECONDS);
    }

    public function finish(string $status = 'done', ?string $abortReason = null): void
    {
        $stage = $status === 'aborted' ? 'aborted' : 'done';
        $this->stage($stage, 1, 1, self::STAGES[$stage]['label']);

        if ($stage !== 'aborted') {
            return;
        }

        $state = $this->raw() ?? [];
        $state['abort_reason'] = trim((string) $abortReason) !== '' ? trim((string) $abortReason) : 'unknown';
        $state['updated_at'] = now()->toIso8601String();
        SafeCache::put(self::CACHE_KEY, $state, self::TTL_SECONDS);
    }

    public function isActive(): bool
    {
        return ! in_array($this->snapshot()['stage'], ['idle', 'done', 'aborted'], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $state = $this->raw();
        if ($state === null) {
            return [
                'stage' => 'idle',
                'stage_label' => self::STAGES['idle']['label'],
                'mode' => null,
                'current' => 0,
                'total' => 0,
                'queued' => 0,
                'failed' => 0,
                'skipped' => 0,
                'unreachable' => 0,
                'message' => self::STAGES['idle']['label'],
                'abort_reason' => null,
                'started_at' => null,
                'updated_at' => null,
                'overall_percent' => 0,
                'active' => false,
            ];
        }

        $stage = (string) ($state['stage'] ?? 'idle');
        $current = (int) ($state['current'] ?? 0);
        $total = (int) ($state['total'] ?? 0);
        $active = ! in_array($stage, ['idle', 'done', 'aborted'], true);

        return [
            'stage' => $stage,
            'stage_label' => self::STAGES[$stage]['label'] ?? $stage,
            'mode' => $state['mode'] ?? null,
            'current' => $current,
            'total' => $total,
            'queued' => (int) ($state['queued'] ?? 0),
            'failed' => (int) ($state['failed'] ?? 0),
            'skipped' => (int) ($state['skipped'] ?? 0),
            'unreachable' => (int) ($state['unreachable'] ?? 0),
            'message' => (string) ($state['message'] ?? ''),
            'abort_reason' => $stage === 'aborted' ? ($state['abort_reason'] ?? null) : null,
            'started_at' => $state['started_at'] ?? null,
            'updated_at' => $state['updated_at'] ?? null,
            'overall_percent' => $this->overallPercent($stage, $current, $total),
            'active' => $active,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function raw(): ?array
    {
        $state = SafeCache::get(self::CACHE_KEY);

        return is_array($state) ? $state : null;
    }

    private function overallPercent(string $stage, int $current, int $total): int
    {
        if ($stage === 'done') {
            return 100;
        }
        if (in_array($stage, ['idle', 'queued'], true)) {
            return 0;
        }
        if ($stage === 'aborted') {
            return $this->completedWeightBefore('fan_out');
        }

        $completed = $this->completedWeightBefore($stage);
        $weight = (int) (self::STAGES[$stage]['weight'] ?? 0);
        $fraction = 1.0;

        if ($total > 0) {
            $fraction = min(1.0, max(0.0, $current / $total));
        } elseif ($current <= 0) {
            $fraction = 0.0;
        }

        return (int) min(99, round($completed + ($weight * $fraction)));
    }

    private function completedWeightBefore(string $stage): int
    {
        $sum = 0;
        foreach (self::STAGES as $name => $meta) {
            if ($name === $stage) {
                break;
            }
            if (in_array($name, ['idle', 'queued', 'done', 'aborted'], true)) {
                continue;
            }
            $sum += (int) $meta['weight'];
        }

        return $sum;
    }
}
