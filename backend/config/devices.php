<?php

return [
    /*
    | Cross-device user sync. Credentials that exist on both vendors (PEM/PIN,
    | card number, keypad password) are pushed to every selected device.
    | Biometric templates are only fanned out to devices of the same vendor:
    | ZKTeco and Hikvision encodings are not convertible.
    */
    'sync' => [
        'enabled' => env('DEVICE_USER_SYNC_ENABLED', true),
        'fanout_enabled' => env('DEVICE_USER_SYNC_FANOUT', true),
        'max_targets' => (int) env('DEVICE_USER_SYNC_MAX_TARGETS', 50),
        'normalize_cards' => env('DEVICE_USER_SYNC_NORMALIZE_CARDS', true),
    ],

    /*
    | Employee lifecycle changes (HRM approve/terminate) are queued immediately
    | on every reachable device. A device that is offline — power cut, cable or
    | network fault — keeps a pending task that the scheduler retries with
    | backoff until it expires. The retry replays only that employee×device pair.
    */
    'change_retry' => [
        'enabled' => (bool) env('DEVICE_CHANGE_RETRY_ENABLED', true),
        'interval_minutes' => max(1, (int) env('DEVICE_CHANGE_RETRY_INTERVAL_MINUTES', 5)),
        'max_attempts' => max(1, (int) env('DEVICE_CHANGE_RETRY_MAX_ATTEMPTS', 6)),
        'expire_hours' => max(1, (int) env('DEVICE_CHANGE_RETRY_EXPIRE_HOURS', 24)),
        'backoff_minutes' => [5, 15, 30, 60, 120, 240],
    ],

    /*
    | Nightly roster convergence (scheduler): refresh the approved HRM
    | directory, then push every active employee onto every approved device.
    | Incremental; runs at local midnight (APP_TIMEZONE, default Asia/Dhaka).
    */
    'nightly_sync' => [
        'enabled' => (bool) env('DEVICE_NIGHTLY_SYNC_ENABLED', true),
        'schedule' => (string) env('DEVICE_NIGHTLY_SYNC_SCHEDULE', '00:00'),
    ],

    /*
    | Both vendors are polled, never dialled, so "online" means "contacted us
    | recently". ZKTeco leaves an /iclock raw log per poll; Hikvision updates
    | `last_seen_at` on every authenticated push.
    */
    'presence' => [
        'zkteco_online_minutes' => max(1, (int) env('ZKTECO_ONLINE_MINUTES', 2)),
        'hikvision_online_minutes' => max(1, (int) env('HIKVISION_ONLINE_MINUTES', 10)),
    ],
];
