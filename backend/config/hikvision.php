<?php

/*
| No new .env value is required. The default below matches the Password
| configured on the terminal's PushSDK tab. Retrieve the effective value with:
|   php artisan hikvision:push-key --show
|
| This is a credential: keep the repository private and prefer the
| HIKVISION_PUSH_PASSWORD override when an independent rotation is available.
*/
$configuredPushPassword = env('HIKVISION_PUSH_PASSWORD');
$defaultPushPassword = 'HikPushKey2026';
$envPasswordConfigured = is_string($configuredPushPassword) && trim($configuredPushPassword) !== '';
$allowEnvOverride = filter_var(env('HIKVISION_PUSH_ALLOW_ENV_OVERRIDE', false), FILTER_VALIDATE_BOOLEAN);
$effectivePushPassword = $allowEnvOverride && $envPasswordConfigured
    ? $configuredPushPassword
    : $defaultPushPassword;

return [
    'enabled' => env('HIKVISION_PUSH_ENABLED', true),

    /*
    | Devices are configured with the platform address in their web UI:
    | System Maintenance > System Management > Network > Device Access > PushSDK.
    | The OTAP path is /{prefix}/{DEVID}/global/0-global/model/service/operate/PUSH/{operation}.
    */
    'prefix' => trim((string) env('HIKVISION_PUSH_PREFIX', 'iot'), '/'),

    'protocol_version' => env('HIKVISION_PROTOCOL_VERSION', '2.0'),

    'auth' => [
        // Default platform credentials. A device row may override them.
        'username' => env('HIKVISION_PUSH_USERNAME', 'admin'),
        'password' => $effectivePushPassword,
        'default_password' => $defaultPushPassword,
        'password_source' => $allowEnvOverride && $envPasswordConfigured
            ? 'env'
            : 'config',
        'iterations' => (int) env('HIKVISION_PUSH_ITERATIONS', 500),

        // The platform challenge is valid for 3 command intervals (spec 7.2).
        'challenge_intervals' => 3,
        'command_interval' => (int) env('HIKVISION_COMMAND_INTERVAL', 5),
        'error_delay' => (int) env('HIKVISION_ERROR_DELAY', 30),

        // Cloudflare normalizes response header names to lowercase, while the
        // Hikvision PushSDK expects the canonical My-Custom-Challenge name.
        // A static Cloudflare response-header transform rule re-adds the
        // canonical name with this fixed value. It MUST match that rule.
        // The challenge is public; this fixed mode is a Cloudflare workaround.
        'static_challenge' => '3866745b5f45fa63dd22e2402364b9edf7702c4da4af4eccffb7a65867db521b',

        'max_login_attempts' => 5,
        'lock_seconds' => (int) env('HIKVISION_LOCK_SECONDS', 60),

        // Only enable for an isolated setup with no platform password.
        'allow_unauthenticated' => env('HIKVISION_PUSH_ALLOW_UNAUTHENTICATED', false),
    ],

    'encryption' => [
        // Commissioning default: the tunnel already provides HTTPS transport.
        // Enable after the terminal is stable; a false value makes AuthInfo
        // advertise isDataEncrypt=false and keeps the Login/Event bodies JSON.
        'enabled' => false,
        'security_versions' => [3, 4],
    ],

    'commands' => [
        // One poll can carry a batch, not a trickle: a full 938-employee roster is
        // otherwise several thousand commands that expire before the terminal
        // ever collects them.
        'limit' => (int) env('HIKVISION_COMMAND_LIMIT', 50),
        'max_per_poll' => (int) env('HIKVISION_COMMAND_MAX_PER_POLL', 50),
        'ttl_minutes' => (int) env('HIKVISION_COMMAND_TTL', 120),
        'max_attempts' => 3,
        // Failed command rows are a diagnostic trail, not a permanent ledger.
        'retention_days' => (int) env('HIKVISION_COMMAND_RETENTION_DAYS', 7),
        // Sweep stuck `pending` user rows every ten minutes and ask each device
        // for its user list, so the Register Users page matches the terminal even
        // when a CommandResult ack was dropped.
        'reconcile_users' => env('HIKVISION_RECONCILE_USERS', true),
    ],

    'raw_logs' => [
        'encrypt' => env('HIKVISION_RAW_LOG_ENCRYPT', true),
        'purge_after_ingest' => env('HIKVISION_RAW_LOG_PURGE', true),
        'retention_days' => (int) env('HIKVISION_RAW_LOG_RETENTION_DAYS', 30),
        'prune_enabled' => env('HIKVISION_PRUNE_ENABLED', true),
        'prune_at' => env('HIKVISION_PRUNE_AT', '03:30'),
        // Bodyless heartbeat: ~17k rows/day per device at a 5s interval, and it
        // buries Event traffic in the panel. Liveness lives on the device row.
        // AuthInfo/Login stay journalled on purpose: frequent re-auth is the
        // signal that the challenge chain is broken.
        'skip_endpoints' => ['CommandRequest'],
    ],

    'security' => [
        'allowed_ips' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('HIKVISION_PUSH_ALLOWED_IPS', ''))
        ))),
        'max_payload_bytes' => (int) env('HIKVISION_MAX_PAYLOAD_BYTES', 8388608),
    ],

    'timezone' => env('HIKVISION_PUSH_TIMEZONE', 'Asia/Dhaka'),

    'events' => [
        // AccessControllerEvent major types 1 and 5 carry authentication/access
        // events depending on firmware; inductiveEventType/attendanceStatus is
        // the primary access signal.
        'access_major_types' => [1, 5],

        // OTAP attendanceStatus -> new_attendance_requests in/out semantics.
        'attendance_status_map' => [
            'checkIn' => 0,
            'overtimeIn' => 0,
            'checkOut' => 1,
            'overtimeOut' => 1,
            'overTimeOut' => 1,
            'breakOut' => 2,
            'breakIn' => 2,
            'undefined' => 2,
        ],

        'categories' => [
            'authenticated' => 'access',
            'authenticationFailed' => 'alarm',
            'openingDoor' => 'door',
            'closingDoor' => 'door',
            'doorException' => 'alarm',
            'remoteOperation' => 'system',
            'timeSynchronization' => 'system',
            'deviceException' => 'alarm',
            'deviceRecovered' => 'system',
            'alarmTriggered' => 'alarm',
            'alarmRecovered' => 'system',
        ],

        'default_category' => 'system',

        /*
        | Event pull. The device stores its own access-event log; we read it over
        | the command channel (POST /ISAPI/AccessControl/AcsEvent) so attendance
        | works even when push is broken, and past punches are recoverable.
        | Config defaults only: no .env value is required.
        */
        'pull_enabled' => true,
        'pull_interval_minutes' => 5,
        'pull_days' => 1,
        'pull_overlap_minutes' => 5,
        'pull_max_pages' => 10,
    ],

    /*
    | Attendance repair. Config defaults only: no .env value is required, so a
    | GitHub push activates it after the updater rebuilds the config cache.
    */
    'attendance_repair' => [
        'enabled' => true,
        'days' => 14,
        // A device clock ahead of the receive day is shifted back, not dropped.
        'clamp_receive_time' => true,
        'future_grace_seconds' => 120,
    ],

    'sync' => [
        // The ten-minute reconcile already reads every device's user list; a
        // search per pushed employee multiplied the outbox by 938 on a full sync.
        'query_after_push' => false,
        'user_query_limit' => 30,
        // Hard bound on roster read-back pagination: a user_search reply that
        // keeps claiming more results stops chaining after this many pages.
        'user_search_max_pages' => 50,
    ],
];
