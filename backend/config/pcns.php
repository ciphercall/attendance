<?php

return [

    /*
    |--------------------------------------------------------------------------
    | PCNS — Project Change Notification Service
    |--------------------------------------------------------------------------
    | Every project instance runs its own isolated PCNS Hub. `app` is the code
    | this instance registered on that hub; every event_key and route_key is
    | prefixed with it at runtime (`{app}.device.offline`, `{app}.device.view`).
    | Permissions are never prefixed (`device.offline.notify`,
    | `employee.absent.notify`, `notification.manage`).
    |
    | This is the generalized Attendance Automation copy: its app code is
    | `attendance_demo` and its hub database is `pcns_attendance_demo`.
    */

    'enabled' => (bool) env('PCNS_ENABLED', false),

    // Sandbox writes outbox rows with status=sandbox and never calls the hub.
    'sandbox' => (bool) env('PCNS_SANDBOX', true),

    'app' => (string) env('PCNS_APP_CODE', 'attendance_demo'),

    // This app is single-company: every record maps to this company reference.
    'company_ref' => (string) env('PCNS_COMPANY_REF', '1'),

    'url' => (string) env('PCNS_URL', ''),
    'key' => (string) env('PCNS_KEY_ID', ''),
    'secret' => (string) env('PCNS_SECRET', ''),
    'reverb_url' => (string) env('PCNS_REVERB_URL', ''),
    'reverb_key' => (string) env('PCNS_REVERB_KEY', ''),
    'origin' => (string) env('PCNS_FRONTEND_ORIGIN', env('APP_URL', 'http://127.0.0.1')),
    'allow_http' => (bool) env('PCNS_ALLOW_HTTP', false),

    /*
    | Device-offline detector. A terminal only leaves an /iclock raw log (ZKTeco)
    | or refreshes `hikvision_devices.last_seen_at` (Hikvision) while it is
    | talking to us, so "offline" is derived from that silence. The grace window
    | keeps a freshly approved terminal from alerting before its first poll.
    */
    'offline' => [
        'grace_minutes' => max(1, (int) env('PCNS_OFFLINE_GRACE_MINUTES', 15)),
    ],

    /*
    | Absent detector. Daily, once the attendance day has closed. Friday and
    | Saturday are the weekend everywhere else in this app
    | (TeamAttendanceDetailsAggregator), so the scan skips them by default.
    */
    'absent' => [
        'cutoff' => (string) env('PCNS_ABSENT_CUTOFF', '18:00'),
        'skip_weekend' => (bool) env('PCNS_ABSENT_SKIP_WEEKEND', true),
        'max_per_scan' => max(1, (int) env('PCNS_ABSENT_MAX_PER_SCAN', 500)),
    ],

];
