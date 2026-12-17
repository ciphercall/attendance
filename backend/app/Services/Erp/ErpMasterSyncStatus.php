<?php

namespace App\Services\Erp;

use App\Support\SafeCache;
use Illuminate\Support\Carbon;

/**
 * Last ERP directory sync outcome, shown on the Device User Sync page.
 *
 * The sync can take a while (it walks every sector), so the page only queues it
 * and reads this snapshot on its existing poll. The scheduler's daily run and
 * the manual button write the same record, so the page always reflects the most
 * recent reconciliation regardless of who triggered it.
 */
class ErpMasterSyncStatus
{
    public const CACHE_KEY = 'erp.master_sync.status';

    public const TTL_SECONDS = 86400;

    public function queued(?int $userId = null): void
    {
        $this->put([
            'status' => 'queued',
            'message' => 'Queued — waiting for a queue worker',
            'queued_at' => now()->toIso8601String(),
            'by' => $userId,
        ]);
    }

    public function running(): void
    {
        $this->put([
            ...$this->snapshot(),
            'status' => 'running',
            'message' => 'Reading the ERP directory',
            'started_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * @param  array<string, int>  $stats
     */
    public function finished(array $stats): void
    {
        $directory = (int) ($stats['directory'] ?? 0);
        $error = is_string($stats['error'] ?? null) && $stats['error'] !== '' ? $stats['error'] : null;

        $this->put([
            'status' => 'done',
            'directory' => $directory,
            'employees' => (int) ($stats['employees'] ?? 0),
            'terminated' => (int) ($stats['terminated'] ?? 0),
            'message' => $error ?? ($directory === 0
                ? 'ERP API disabled or unreachable — nothing was changed'
                : null),
            'finished_at' => now()->toIso8601String(),
        ]);
    }

    public function failed(string $error): void
    {
        $this->put([
            'status' => 'failed',
            'message' => $error,
            'finished_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $value = SafeCache::get(self::CACHE_KEY, []);

        return is_array($value) ? $value : [];
    }

    public function line(): string
    {
        $snapshot = $this->snapshot();
        $status = (string) ($snapshot['status'] ?? 'idle');

        if ($status === 'idle') {
            return 'ERP directory sync: not run from this page yet.';
        }

        if ($status === 'failed') {
            // Show when it failed: an old failure left in the cache otherwise
            // reads as a live error long after the cause was fixed.
            $finishedAt = $snapshot['finished_at'] ?? null;
            $when = is_string($finishedAt) && $finishedAt !== ''
                ? ' at '.Carbon::parse($finishedAt)->format('Y-m-d H:i')
                : '';

            return 'ERP directory sync failed'.$when.': '.((string) ($snapshot['message'] ?? 'unknown error'));
        }

        if ($status === 'queued' || $status === 'running') {
            return 'ERP directory sync: '.((string) ($snapshot['message'] ?? $status));
        }

        $line = sprintf(
            'ERP directory: %d · local: %d · terminated: %d',
            (int) ($snapshot['directory'] ?? 0),
            (int) ($snapshot['employees'] ?? 0),
            (int) ($snapshot['terminated'] ?? 0),
        );

        if (! empty($snapshot['message'])) {
            $line .= ' — '.$snapshot['message'];
        }

        if (! empty($snapshot['finished_at'])) {
            try {
                $line .= ' · '.now()->parse($snapshot['finished_at'])->format('Y-m-d H:i');
            } catch (\Throwable) {
                // Keep the counts even if the timestamp cannot be parsed.
            }
        }

        return $line;
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function put(array $value): void
    {
        SafeCache::put(self::CACHE_KEY, $value, self::TTL_SECONDS);
    }
}
