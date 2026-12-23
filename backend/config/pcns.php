<?php

return [

    /*
    |--------------------------------------------------------------------------
    | PCNS — Project Change Notification Service
    |--------------------------------------------------------------------------
    | Notifications are embedded in this project: every rule match writes
    | `pcns_events` / `pcns_notifications` rows in this database and the
    | `/pcns/*` inbox reads them directly. There is no external hub.
    |
    | `app` is the code this instance prefixes its event and route keys with
    | (`{app}.device.offline`, `{app}.device.view`). Permissions are never
    | prefixed (`device.offline.notify`, `employee.absent.notify`,
    | `notification.manage`).
    |
    | This is the generalized Attendance Automation copy: its app code is
    | `attendance_demo`. Realtime push is optional — it turns on only when a
    | same-origin Reverb app is configured (REVERB_APP_ID / KEY / SECRET, see
    | config/reverb.php); without it the bell and inbox poll.
    */

    'enabled' => (bool) env('PCNS_ENABLED', false),

    // Sandbox writes the pcns_events row with status=sandbox and no inbox rows.
    'sandbox' => (bool) env('PCNS_SANDBOX', true),

    'app' => (string) env('PCNS_APP_CODE', 'attendance_demo'),

    // This app is single-company: every record maps to this company reference.
    'company_ref' => (string) env('PCNS_COMPANY_REF', '1'),

    // Optional same-origin Reverb channel. `reverb_url` is the browser-facing
    // ws(s) URL (unset = derive from the current request host);
    // `reverb_internal_url` is the server-to-server publish endpoint used for
    // the best-effort `inbox.changed` signal after commit.
    'reverb_url' => env('PCNS_REVERB_URL'),
    'reverb_internal_url' => env('PCNS_REVERB_INTERNAL_URL', 'http://127.0.0.1:8080'),

    'origin' => (string) env('PCNS_FRONTEND_ORIGIN', env('APP_URL', 'http://127.0.0.1')),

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
