<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Sales API (sales-api)
    |--------------------------------------------------------------------------
    |
    | Zone / company / sector / dealer masters. Separate from the `erp`
    | config above, which points at HRM (hrm) for sector and employee
    | lookups — a different application with a different schema.
    |
    | Zones and sectors are read live from these endpoints; neither is mirrored.
    | `mkt_companies` **is** mirrored, but only to fill gaps:
    | `marketing:sync-companies` inserts a Sales company only when this
    | application does not already hold that name, so a curated row is never
    | overwritten by an upstream rename. The zone-to-sector mirror that used to
    | live here was retired in `2026_10_02_100000_remove_marketing_org_master`.
    | Both `/api/get-zone` and `/api/all-dealer-lists` are public, so no token is
    | sent. Every join made from the synced rows is by NAME: ids are assigned
    | independently per system.
    |
    | ## Why the defaults are non-empty
    |
    | These defaults are the production values, baked into the repo on
    | purpose. The deployment target is the server's copy of this project,
    | refreshed by the GitHub updater, and there is no way to hand-edit an
    | env var on it — so a variable that only exists in `.env` would never
    | reach the stack the phone actually talks to, and the mobile forms would
    | silently keep showing "Unresolved" forever.
    |
    | `SALES_API_ENABLED` therefore defaults to **true** and the base URL to
    | the live Sales host. Both are still overridable by env, so a local or
    | staging deployment that points somewhere else only has to set them.
    |
    | The endpoints are public read-only masters, so nothing secret lives
    | here — only a hostname.
    |
    */
    'base_url' => rtrim((string) env('SALES_API_BASE_URL', 'https://sales.ciphercall.dev'), '/'),
    'timeout' => (int) env('SALES_API_TIMEOUT', 15),
    'cache_ttl' => (int) env('SALES_API_CACHE_TTL', 300),
    'enabled' => (bool) env('SALES_API_ENABLED', true),
];