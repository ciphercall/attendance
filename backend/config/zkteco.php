<?php

/*
 * TransTables tells the ZKTeco device which tables to upload. "Transaction"
 * carries attendance punches; without it the device only syncs users and
 * attendance silently stops. Force-include User + Transaction so a stray
 * ZKTECO_TRANS_TABLES value can never disable attendance, unless an operator
 * explicitly opts into the temporary backlog-suppression workaround via
 * ZKTECO_ALLOW_ATTENDANCE_SUPPRESSION=true.
 */
$zktecoAllowAttendanceSuppression = filter_var(env('ZKTECO_ALLOW_ATTENDANCE_SUPPRESSION', false), FILTER_VALIDATE_BOOLEAN);
$zktecoTransTableParts = array_values(array_filter(
    array_map('trim', preg_split('/[\s,]+/', (string) env('ZKTECO_TRANS_TABLES', 'User Transaction')) ?: []),
    static fn ($table) => $table !== ''
));

if (! $zktecoAllowAttendanceSuppression) {
    foreach (['User', 'Transaction'] as $zktecoRequiredTable) {
        $zktecoHasRequiredTable = false;
        foreach ($zktecoTransTableParts as $zktecoExistingTable) {
            if (strcasecmp($zktecoExistingTable, $zktecoRequiredTable) === 0) {
                $zktecoHasRequiredTable = true;
                break;
            }
        }
        if (! $zktecoHasRequiredTable) {
            $zktecoTransTableParts[] = $zktecoRequiredTable;
        }
    }
}

$zktecoTransTables = implode(' ', $zktecoTransTableParts);
if ($zktecoTransTables === '') {
    $zktecoTransTables = 'User Transaction';
}

return [
    /*
    |--------------------------------------------------------------------------
    | ZKTeco ADMS / Security PUSH Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for the ZKTeco Security PUSH protocol (v3.1.2).
    | Init responses are built in AdmsController from iclock.init_options.
    |
    */
    'iclock' => [
        /*
         * Commands to send via GET /iclock/service/control (Security PUSH).
         * Format: 'C:{CMDID}:COMMAND_DESC COMMAND_DETAIL'
         * Placeholders: {CMDID} auto-replaced, {SN} replaced with device serial.
         */
        'security_push_commands' => [],

        /*
         * Commands to send via GET /iclock/getrequest (Attendance PUSH).
         */
        'getrequest_commands' => [],

        /*
         * Base key=value lines for GET /iclock/cdata init and POST /iclock/push.
         * RegistryCode and SessionID are injected at runtime.
         */
        'init_options' => [
            'ServerVersion' => '3.0.1',
            'ServerName' => 'LaravelADMS',
            'PushProtVer' => '3.1.2',
            'ErrorDelay' => '60',
            'RequestDelay' => '5',
            'TransTimes' => '00:00;14:00',
            'TransInterval' => '1',
            'TransTables' => $zktecoTransTables,
            'Realtime' => '1',
            'TimeoutSec' => '10',
            // SenseFace / Push SDK: sync device wall clock from server (Asia/Dhaka = +06:00).
            'TimeZone' => (string) env('ZKTECO_ADMS_TIMEZONE', '+06:00'),
            'SyncTime' => (string) env('ZKTECO_ADMS_SYNC_TIME', '3600'),
        ],

        /*
         * When device sends PushOptionsFlag=1 on init, append this line to the response.
         * Required by Security PUSH protocol for SenseFace / access-control devices.
         */
        'push_options' => 'RegDeviceType,FingerFunOn,FaceFunOn,FPVersion,FaceVersion,NetworkType,HardwareId3,HardwareId5,HardwareId56,LicenseStatus3,LicenseStatus5,LicenseStatus56',
    ],

    /*
     * Delivering commands on ping/cdata is NOT protocol-valid for SenseFace 3A.
     * Commands must be delivered only via GET /iclock/getrequest (or service/control).
     */
    'command_poll_fallback_enabled' => (bool) env('ZKTECO_COMMAND_POLL_FALLBACK_ENABLED', false),
    'command_poll_fallback_seconds' => (int) env('ZKTECO_COMMAND_POLL_FALLBACK_SECONDS', 90),

    /*
     * Firmware name budget for DATA UPDATE user Name=. SenseFace stores the
     * name in a fixed byte buffer and expects ASCII.
     *
     * 40 rather than 24: a production terminal was observed holding a 37-byte
     * legacy name ("Md Nazrul Islam Liton (#1 <dot> emp-100)"), so its buffer is
     * provably at least that large, and 24 was cutting names that fit. Verify
     * with `php artisan zkteco:name-probe <pin>` before trusting a larger value:
     * a firmware with a smaller real limit fails silently.
     */
    'device_name_max_bytes' => max(8, (int) env('ZKTECO_DEVICE_NAME_MAX_BYTES', 40)),
    'hikvision_name_max_bytes' => max(8, (int) env('ZKTECO_HIKVISION_NAME_MAX_BYTES', 32)),

    /*
     * Person-write command form. ZKTeco documents USERINFO for person records,
     * while this codebase has always sent lowercase "user" and the firmware
     * acknowledges it either way — an ack proves nothing about whether the name
     * changed. Leave this on "user" and settle it per terminal with
     * `php artisan zkteco:name-probe <pin> --syntax=both`; only switch after
     * that says USERINFO is the form the device honours.
     */
    'user_write_syntax' => (string) env('ZKTECO_USER_WRITE_SYNTAX', 'user'),
    // How many times a rename may be queued for the same device+pin before the
    // sync stops retrying and records a warning instead of looping forever.
    'rename_requeue_max_attempts' => max(1, (int) env('ZKTECO_RENAME_REQUEUE_MAX_ATTEMPTS', 3)),

    'dashboard' => [
        'stats_cache_seconds' => (int) env('ZKTECO_DASHBOARD_STATS_CACHE_SECONDS', 15),
        'snapshot_cache_seconds' => (int) env('ZKTECO_DASHBOARD_SNAPSHOT_CACHE_SECONDS', 30),
        'auto_queue_user_queries' => (bool) env('ZKTECO_AUTO_QUEUE_USER_QUERIES', false),
        'user_sync_include_userinfo_query' => (bool) env('ZKTECO_USER_SYNC_INCLUDE_USERINFO_QUERY', true),
        // A user write the terminal never collected is stale after this window.
        // Without it a rename sweep leaves undeliverable DATA UPDATE rows pending
        // forever and the backlog counter never recovers.
        'user_sync_expire_minutes' => (int) env('ZKTECO_USER_SYNC_EXPIRE_MINUTES', 60),
        'user_import_reconcile_window_seconds' => (int) env('ZKTECO_USER_IMPORT_RECONCILE_WINDOW_SECONDS', 300),
        'user_query_cooldown_seconds' => (int) env('ZKTECO_USER_QUERY_COOLDOWN_SECONDS', 3600),
        'transaction_query_stale_seconds' => max(300, (int) (
            env('ZKTECO_TRANSACTION_QUERY_STALE_SECONDS') !== null && env('ZKTECO_TRANSACTION_QUERY_STALE_SECONDS') !== ''
                ? env('ZKTECO_TRANSACTION_QUERY_STALE_SECONDS')
                : env('ZKTECO_TRANSACTION_STALE_SECONDS', 300)
        )),
        'transaction_query_cooldown_seconds' => max(900, (int) env('ZKTECO_TRANSACTION_QUERY_COOLDOWN_SECONDS', 900)),
        'query_command_expire_seconds' => (int) env('ZKTECO_QUERY_COMMAND_EXPIRE_SECONDS', 120),
        // Raw-log aggregates (totals, endpoint/upload stats, device discovery) window.
        'raw_log_stats_window_hours' => max(1, (int) env('ZKTECO_DASHBOARD_RAW_LOG_WINDOW_HOURS', 48)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Raw log lifecycle (production-ready defaults; .env overrides optional)
    |--------------------------------------------------------------------------
    |
    | Slim heartbeats and post-ingest body purge are enabled by default.
    | No ZKTECO_RAW_LOG_* entries are required in .env unless you need to override.
    |
    */
    'raw_log' => [
        'heartbeat_mode' => (string) env('ZKTECO_RAW_LOG_HEARTBEAT_MODE', 'slim'),
        'store_headers' => (bool) env('ZKTECO_RAW_LOG_STORE_HEADERS', false),
        'purge_body_after_ingest' => (bool) env('ZKTECO_RAW_LOG_PURGE_BODY_AFTER_INGEST', true),
        'processed_metadata_grace_hours' => (int) env('ZKTECO_RAW_LOG_PROCESSED_GRACE_HOURS', 48),
        'heartbeat_retention_hours' => (int) env('ZKTECO_RAW_LOG_HEARTBEAT_RETENTION_HOURS', 48),
    ],

    /*
    |--------------------------------------------------------------------------
    | Retention and scheduled cleanup (production-ready defaults)
    |--------------------------------------------------------------------------
    |
    | Dashboard bulk purge uses allowed_purge_days (1, 7, 14, 30). Scheduled jobs
    | run when prune_enabled is true (default) and the scheduler container is up.
    |
    */
    'retention' => [
        'prune_enabled' => (bool) env('ZKTECO_PRUNE_ENABLED', true),
        'schedule' => (string) env('ZKTECO_PRUNE_SCHEDULE', '03:15'),
        'raw_log_days' => (int) env('ZKTECO_RAW_LOG_RETENTION_DAYS', 2),
        'access_event_days' => (int) env('ZKTECO_ACCESS_EVENT_RETENTION_DAYS', 90),
        'device_status_days' => (int) env('ZKTECO_DEVICE_STATUS_RETENTION_DAYS', 14),
        'command_days' => (int) env('ZKTECO_COMMAND_RETENTION_DAYS', 14),
        'default_purge_days' => (int) env('ZKTECO_DEFAULT_PURGE_DAYS', 30),
        'allowed_purge_days' => [1, 7, 14, 30],
        'purge_unparsed_bodies_on_prune' => (bool) env('ZKTECO_PRUNE_PURGE_UNPARSED_BODIES', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Mobile geo FCM wake (optional)
    |--------------------------------------------------------------------------
    |
    | Disabled by default. Requires a Firebase service account JSON and
    | GEO_FCM_WAKE_ENABLED=true. Schedule runs zkteco:geo-fcm-wake every
    | geo_fcm_wake.interval_minutes when enabled.
    |
    */
    'geo_fcm_wake' => [
        'enabled' => (bool) env('GEO_FCM_WAKE_ENABLED', false),
        'credentials' => (string) env('FIREBASE_CREDENTIALS', ''),
        'project_id' => (string) env('FIREBASE_PROJECT_ID', ''),
        'interval_minutes' => max(1, (int) env('GEO_FCM_WAKE_INTERVAL_MINUTES', 5)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Attendance anomaly repair (scheduler)
    |--------------------------------------------------------------------------
    |
    | Runs inside the Docker scheduler container via schedule:work.
    | Scans recent zkteco attendance requests and rebuilds dates/times from
    | surviving access events. Disable with ZKTECO_ATTENDANCE_REPAIR_ENABLED=false.
    |
    */
    'clamp_receive_time' => (bool) env('ZKTECO_CLAMP_RECEIVE_TIME', true),

    /*
    | Grace (seconds) when ignoring machine punches for attendance: event_time ahead of
    | server now() or ahead of recorded_at. Events are still stored; HH:MM is never
    | rewritten at ingest. Premature outs on rows are also cleared by repair sanitize.
    */
    'clamp_future_event_seconds' => max(0, (int) env('ZKTECO_CLAMP_FUTURE_EVENT_SECONDS', 120)),

    /*
    | Optional debounce (minutes) before a later punch may extend out.
    | Default 0 = last-punch-wins: every punch after in updates out.
    */
    'attendance_out_min_gap_minutes' => max(0, (int) env('ZKTECO_ATTENDANCE_OUT_MIN_GAP_MINUTES', 0)),

    // php-fpm: reset opcache on first HTTP request after .zkteco-backend-sha changes.
    'opcache_reset_on_deploy_sha' => (bool) env('ZKTECO_OPCACHE_RESET_ON_DEPLOY_SHA', true),

    // Recover null requested_in_time/out_time from a prior PostgreSQL dump after deploy.
    'recovery_from_dump' => [
        'enabled' => (bool) env('ZKTECO_RECOVERY_FROM_DUMP_ENABLED', true),
        'dump_path' => (string) env('ZKTECO_RECOVERY_FROM_DUMP_PATH', 'storage/app/dumps/zkteco-latest.dump'),
        // Cap the recovery window; rows older than this are not touched.
        'window_days' => max(1, (int) env('ZKTECO_RECOVERY_FROM_DUMP_WINDOW_DAYS', 30)),
        // Safety: validate dump time format and year range before applying
        'validate_time_format' => (bool) env('ZKTECO_RECOVERY_VALIDATE_TIME_FORMAT', true),
        'min_year' => max(2000, (int) env('ZKTECO_RECOVERY_MIN_YEAR', 2000)),
        'max_year' => max(2100, (int) env('ZKTECO_RECOVERY_MAX_YEAR', 2100)),
    ],

    'attendance_repair' => [
        'enabled' => (bool) env('ZKTECO_ATTENDANCE_REPAIR_ENABLED', true),
        'interval_minutes' => max(1, (int) env('ZKTECO_ATTENDANCE_REPAIR_INTERVAL_MINUTES', 15)),
        'days' => max(1, (int) env('ZKTECO_ATTENDANCE_REPAIR_DAYS', 14)),
        'enrich_enabled' => (bool) env('ZKTECO_ATTENDANCE_REPAIR_ENRICH_ENABLED', true),
        'enrich_max_pins_per_run' => max(1, (int) env('ZKTECO_ATTENDANCE_REPAIR_ENRICH_MAX_PINS', 150)),
        'master_sync_enabled' => (bool) env('ZKTECO_ATTENDANCE_REPAIR_MASTER_SYNC_ENABLED', true),
        'clamp_receive_time' => (bool) env('ZKTECO_ATTENDANCE_REPAIR_CLAMP_RECEIVE_TIME', true),
        'clamp_future' => (bool) env('ZKTECO_ATTENDANCE_REPAIR_CLAMP_FUTURE', false),
        // After GitHub updater writes .zkteco-backend-sha, heal dump/day-shift Ins within ~1 minute.
        'after_deploy_sha' => (bool) env('ZKTECO_ATTENDANCE_REPAIR_AFTER_DEPLOY_SHA', true),
    ],

    /*
    | Geo presence on Reports → Geo Tracking. Inferred from latest mobile_location_pings
    | (not iClock heartbeats). Online = recent foreground ping; background = recent
    | background/fcm_wake or slightly stale foreground; else offline.
    */
    'geo' => [
        'presence' => [
            'online_seconds' => max(60, (int) env('ZKTECO_GEO_PRESENCE_ONLINE_SECONDS', 720)),
            'background_seconds' => max(60, (int) env('ZKTECO_GEO_PRESENCE_BACKGROUND_SECONDS', 2100)),
            'roster_lookback_hours' => max(1, (int) env('ZKTECO_GEO_PRESENCE_ROSTER_HOURS', 24)),
        ],
    ],
];

