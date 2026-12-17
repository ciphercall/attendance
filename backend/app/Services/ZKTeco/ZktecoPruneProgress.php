<?php

namespace App\Services\ZKTeco;

use App\Support\SafeCache;
use Illuminate\Support\Carbon;

class ZktecoPruneProgress
{
    public const CACHE_KEY = 'zkteco.prune.progress';

    public const TTL_SECONDS = 21600;

    /** @var array<string, array{weight: int, label: string}> */
    public const STAGES = [
        'idle' => ['weight' => 0, 'label' => 'Daily prune idle'],
        'queued' => ['weight' => 0, 'label' => 'Queued daily prune'],
        'backfill' => ['weight' => 70, 'label' => 'Backfilling leftover packets'],
        'repair' => ['weight' => 15, 'label' => 'Repairing attendance'],
        'delete' => ['weight' => 5, 'label' => 'Deleting old telemetry'],
        'leftover' => ['weight' => 3, 'label' => 'Purging leftover bodies'],
        'unparsed' => ['weight' => 2, 'label' => 'Purging remaining bodies'],
        'vacuum' => ['weight' => 5, 'label' => 'Updating planner stats (VACUUM ANALYZE)'],
        'done' => ['weight' => 0, 'label' => 'Daily prune completed'],
        'aborted' => ['weight' => 0, 'label' => 'Daily prune aborted'],
    ];

    public function start(): void
    {
        $now = now()->toIso8601String();
        SafeCache::put(self::CACHE_KEY, [
            'stage' => 'backfill',
            'current' => 0,
            'total' => 0,
            'message' => self::STAGES['backfill']['label'],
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

    public function advance(int $current, ?int $total = null): void
    {
        $state = $this->raw();
        if ($state === null) {
            return;
        }

        $state['current'] = max(0, $current);
        if ($total !== null) {
            $state['total'] = max(0, $total);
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

        $reason = trim((string) $abortReason);
        $state = $this->raw() ?? [];
        $state['abort_reason'] = $reason !== '' ? $reason : 'unknown';
        $state['updated_at'] = now()->toIso8601String();
        SafeCache::put(self::CACHE_KEY, $state, self::TTL_SECONDS);
    }

    public function isActive(): bool
    {
        $snap = $this->snapshot();

        return ! in_array($snap['stage'], ['idle', 'done', 'aborted'], true);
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

        $current = (int) ($state['current'] ?? 0);
        $total = (int) ($state['total'] ?? 0);
        $percent = $this->overallPercent($stage, $current, $total);
        $etaSeconds = $this->etaSeconds($state, $percent);
        $active = ! in_array($stage, ['idle', 'done', 'aborted'], true);

        $abortReason = $stage === 'aborted' ? $this->normalizeAbortReason($state['abort_reason'] ?? null) : null;

        return [
            'stage' => $stage,
            'stage_label' => self::STAGES[$stage]['label'] ?? $stage,
            'current' => $current,
            'total' => $total,
            'message' => (string) ($state['message'] ?? ''),
            'abort_reason' => $abortReason,
            'abort_reason_label' => $stage === 'aborted' ? $this->abortReasonLabel($abortReason) : null,
            'started_at' => $state['started_at'] ?? null,
            'started_at_label' => $this->startedAtLabel($state['started_at'] ?? null),
            'updated_at' => $state['updated_at'] ?? null,
            'overall_percent' => $percent,
            'eta_seconds' => $etaSeconds,
            'eta_label' => $this->etaLabel($etaSeconds, $percent, $stage),
            'active' => $active,
            'schedule' => $this->schedule(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function idleSnapshot(): array
    {
        $schedule = $this->schedule();

        return [
            'stage' => 'idle',
            'stage_label' => self::STAGES['idle']['label'],
            'current' => 0,
            'total' => 0,
            'message' => self::STAGES['idle']['label'],
            'abort_reason' => null,
            'abort_reason_label' => null,
            'started_at' => null,
            'started_at_label' => null,
            'updated_at' => null,
            'overall_percent' => 0,
            'eta_seconds' => null,
            'eta_label' => 'Next scheduled '.$schedule,
            'active' => false,
            'schedule' => $schedule,
        ];
    }

    private function schedule(): string
    {
        return (string) config('zkteco.retention.schedule', '03:15');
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
            return $this->completedWeightBefore('vacuum');
        }

        $completed = $this->completedWeightBefore($stage);
        $weight = (int) (self::STAGES[$stage]['weight'] ?? 0);
        $fraction = 1.0;
        if ($total > 0) {
            $fraction = min(1.0, $current / $total);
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

    /**
     * @param  array<string, mixed>  $state
     */
    private function etaSeconds(array $state, int $percent): ?int
    {
        if ($percent <= 2 || $percent >= 100) {
            return null;
        }

        $startedAt = isset($state['started_at']) ? Carbon::parse($state['started_at']) : null;
        if ($startedAt === null) {
            return null;
        }

        $elapsed = max(1, $startedAt->diffInSeconds(now()));

        return (int) max(1, round(($elapsed / ($percent / 100)) - $elapsed));
    }

    private function etaLabel(?int $etaSeconds, int $percent, string $stage = ''): string
    {
        if ($stage === 'idle') {
            return 'Next scheduled '.$this->schedule();
        }
        if ($stage === 'queued') {
            return 'Waiting for a worker to start the job…';
        }
        if ($stage === 'done') {
            return 'Finished. Allocated size drops only after /zkteco-vr.php (VACUUM FULL).';
        }
        if ($stage === 'aborted') {
            return 'Stopped before completion.';
        }
        if ($percent >= 100) {
            return 'Finishing…';
        }
        if ($etaSeconds === null) {
            return 'Calculating remaining time…';
        }

        if ($etaSeconds < 60) {
            return 'About '.$etaSeconds.' sec remaining';
        }

        $minutes = (int) max(1, round($etaSeconds / 60));

        return 'About '.$minutes.' min remaining';
    }

    private function normalizeAbortReason(mixed $reason): ?string
    {
        $code = trim((string) $reason);

        return $code !== '' ? $code : null;
    }

    private function abortReasonLabel(?string $reason): ?string
    {
        if ($reason === null || $reason === '') {
            return null;
        }

        if (str_starts_with($reason, 'attendance_repair_failed')) {
            $detail = trim(ltrim(substr($reason, strlen('attendance_repair_failed')), ': '));
            $label = 'Attendance date repair failed. Telemetry was not deleted.';

            return $detail !== '' ? $label.' '.$detail : $label;
        }

        return match ($reason) {
            'backfill_failed' => 'Analytics backfill failed.',
            'unknown' => 'Stopped before completion.',
            default => $reason,
        };
    }

    private function startedAtLabel(mixed $startedAt): ?string
    {
        if ($startedAt === null || $startedAt === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $startedAt)
                ->timezone((string) config('app.timezone', 'Asia/Dhaka'))
                ->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }
}
