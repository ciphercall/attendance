<?php

return [
    'base_url' => rtrim((string) env('ERP_API_BASE_URL', ''), '/'),
    'token' => env('ERP_API_TOKEN'),
    'timeout' => (int) env('ERP_API_TIMEOUT', 15),
    // Team-attendance grid proxy: the HRM grid for a 100-employee page can
    // legitimately take longer than the generic 15s cap, and an aborted fetch
    // surfaces in the browser as a bare "Failed to fetch". Route-scoped only.
    'team_grid_timeout' => max(1, (int) env('ERP_API_TEAM_GRID_TIMEOUT', 30)),
    // Shorter timeout for Livewire/UI enrichment so a slow ERP cannot stack 15s waits.
    // Never use per-employee inside the team-attendance aggregator — use the
    // batch shift-windows endpoint instead (see ErpApiClient::employeeShiftWindowsBulk).
    'ui_timeout' => max(1, (int) env('ERP_API_UI_TIMEOUT', 5)),
    'cache_ttl' => (int) env('ERP_API_CACHE_TTL', 300),
    'negative_cache_ttl' => max(30, (int) env('ERP_API_NEGATIVE_CACHE_TTL', 120)),
    'sector_employee_batch_limit' => (int) env('ERP_SECTOR_EMPLOYEE_BATCH_LIMIT', 500),
    // Page size for the approved employee-facility directory (HRM caps it at 1000).
    'facility_page_limit' => (int) env('ERP_FACILITY_PAGE_LIMIT', 1000),
    'enabled' => (bool) env('ERP_API_ENABLED', false),
    'auth_bridge_enabled' => (bool) env('ERP_AUTH_BRIDGE_ENABLED', false),
    'auth_login_path' => (string) env('ERP_AUTH_LOGIN_PATH', '/api/v1/a/login'),
    'auth_logout_path' => (string) env('ERP_AUTH_LOGOUT_PATH', '/api/v1/logout'),
    'auth_timeout' => (int) env('ERP_AUTH_TIMEOUT', 15),
    // Daily refresh of the read-only ERP mirrors (sectors, departments,
    // designations, employees). Gated on `erp.enabled`, since a disabled ERP has
    // nothing to sync from; enabled by default once the ERP itself is enabled.
    'master_sync' => [
        'enabled' => (bool) env('ERP_MASTER_SYNC_ENABLED', true),
        'schedule' => (string) env('ERP_MASTER_SYNC_SCHEDULE', '02:30'),
    ],

    /*
    | The approved-employee directory is the only feed of who may sit on a
    | terminal. Employees missing from it are marked terminated locally so they
    | stop being synced and can be purged from the devices. The ratio guard
    | stops a partial/empty ERP response from mass-terminating the roster: the
    | sweep only runs when the fetched directory is at least this fraction of
    | the currently approved local count.
    */
    'prune_missing_from_directory' => (bool) env('ERP_PRUNE_MISSING_DIRECTORY', true),
    'prune_missing_min_ratio' => (float) env('ERP_PRUNE_MISSING_MIN_RATIO', 0.8),
];
