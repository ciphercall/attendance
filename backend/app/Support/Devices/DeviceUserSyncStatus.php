<?php

namespace App\Support\Devices;

/**
 * Vocabulary for the per-credential sync state shown on the device user sync
 * page. The status is derived from the device command rows (the only real
 * evidence of what a terminal received), not from the optimistic
 * `device_user_sync_states` timestamps.
 */
final class DeviceUserSyncStatus
{
    public const NOT_SYNCED = 'not_synced';

    public const PENDING = 'pending';

    public const SENT = 'sent';

    public const ACKED = 'acked';

    public const FAILED = 'failed';

    public const UNSUPPORTED = 'unsupported';

    /** @var list<string> */
    public const ALL = [
        self::NOT_SYNCED,
        self::PENDING,
        self::SENT,
        self::ACKED,
        self::FAILED,
        self::UNSUPPORTED,
    ];

    /**
     * Credentials the page renders as a matrix column.
     *
     * @var array<string, string>
     */
    public const CREDENTIALS = [
        'pin' => 'PIN',
        'card' => 'Card',
        'password' => 'Password',
        'face' => 'Face',
        'fingerprint' => 'Fingerprint',
    ];

    public static function label(string $status): string
    {
        return match ($status) {
            self::ACKED => 'Synced',
            self::SENT => 'Sent',
            self::PENDING => 'Pending',
            self::FAILED => 'Failed',
            self::UNSUPPORTED => 'Unsupported',
            default => 'Not synced',
        };
    }

    /**
     * Maps onto the project's `ui-badge` / `zk-status-chip` variants.
     */
    public static function tone(string $status): string
    {
        return match ($status) {
            self::ACKED => 'success',
            self::SENT, self::PENDING => 'warning',
            self::FAILED => 'danger',
            self::UNSUPPORTED => 'info',
            default => 'neutral',
        };
    }

    public static function isSynced(string $status): bool
    {
        return $status === self::ACKED;
    }

    /**
     * Roll-up for one employee across devices: synced only when every target
     * reports acked, failed if any failed, otherwise in progress.
     *
     * @param  list<string>  $statuses
     */
    public static function rollUp(array $statuses): string
    {
        if ($statuses === []) {
            return self::NOT_SYNCED;
        }

        if (in_array(self::FAILED, $statuses, true)) {
            return self::FAILED;
        }

        $relevant = array_values(array_filter(
            $statuses,
            fn (string $status) => $status !== self::UNSUPPORTED,
        ));

        if ($relevant === []) {
            return self::UNSUPPORTED;
        }

        if (count(array_filter($relevant, fn (string $s) => $s === self::ACKED)) === count($relevant)) {
            return self::ACKED;
        }

        if (in_array(self::SENT, $statuses, true) || in_array(self::PENDING, $statuses, true)) {
            return self::PENDING;
        }

        return self::NOT_SYNCED;
    }
}
