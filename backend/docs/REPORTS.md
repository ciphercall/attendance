# Reports (Attendance App intelligence)

Web reporting module for data already collected by **Attandance_App** into ZKTeco Postgres.

## Pages

| Route | Permission | Source data |
|-------|------------|-------------|
| `/reports` | `reports.hub.view` | KPI rollups across requests, devices, geo, marketing |
| `/reports/attendance` | `reports.attendance.view` **or** `attendance.requests.view` | `new_attendance_requests` (+ ERP mirror names) |
| `/reports/android-app` | `reports.android.view` | Android punches + `new_attendance_devices` |
| `/reports/geo-tracking` | `reports.geo.view` | `mobile_location_pings` (Google Maps trail) |
| `/reports/location-history` | `reports.geo.view` | `mobile_location_pings` — per-user trail replay (date + time range, source, accuracy, address search) |
| `/reports/marketing` | `reports.marketing.view` | `mkt_visits`, surveys, follow-ups, attachments |
| `/reports/markets` | `reports.markets.view` | `mkt_markets` master list |
| `/reports/markets/visits` | `reports.markets.view` | `mkt_visits` with market + trail map |
| `/reports/dealers` | `reports.dealers.view` | `mkt_parties` (`dealer`) |
| `/reports/dealers/visits` | `reports.dealers.view` | dealer `mkt_visits` + trail map |
| `/reports/farms` | `reports.farms.view` | `mkt_parties` (`farm` / `farmer`) |
| `/reports/farms/visits` | `reports.farms.view` | `mkt_farm_surveys` + trail map |

Printable full-grid document views (all matched rows — no 120-row preview cap — rendered as a clean document to print or save as PDF):

| Route | Permission | Report |
|-------|------------|--------|
| `/reports/markets/grid` | `reports.markets.view` | Markets (master list) |
| `/reports/markets/visits/grid` | `reports.markets.view` | Market Visits |
| `/reports/markets/{market}/print` | `reports.markets.view` | Market Survey (single record) |
| `/reports/dealers/grid` | `reports.dealers.view` | Dealers (master list) |
| `/reports/dealers/visits/grid` | `reports.dealers.view` | Dealer Visits |
| `/reports/dealers/visits/{visit}/print` | `reports.dealers.view` | Dealer Visit (single record) |
| `/reports/farms/grid` | `reports.farms.view` | Farms (master list) |
| `/reports/farms/visits/grid` | `reports.farms.view` | Farm Visits |
| `/reports/farms/visits/{survey}/print` | `reports.farms.view` | Farm Visit Report (single record) |
| `/reports/marketing/grid` | `reports.marketing.view` | Marketing Field |
| `/reports/followups` | `reports.marketing.view` | Follow-ups (list) |
| `/reports/followups/grid` | `reports.marketing.view` | Follow-ups (full grid) |
| `/reports/location-history/grid` | `reports.geo.view` | Location History |

Grid documents accept the same filters as their parent page via query string (e.g. `?date_from=…&date_to=…&zone_id=…&geo=with`) and are capped at 5,000 rows per document. Every grid document now carries a trailing **Photos** column with the record's attachment count. Single-record print documents (`…/print`) reproduce the mobile paper form for one record and print/save as PDF from the browser.

Navigation in [`config/navigation.php`](../config/navigation.php):

- **Markets, Dealers and Farms** — six flat leaves: Markets, Market Visits, Dealers, Dealer Visits, Farms, Farm Visits
- **Tracking and Reports** — Reports Hub, Attendance Report, Android App Analytics, Geo Tracking, Location History, Marketing Field

## Features

- Sticky filter bar (date range defaults to last 14 days on visit pages) with icon buttons for Apply, CSV, and Print. The five map pages (Geo Tracking, Location History, Market/Dealer/Farm Visits) use the **three-row filter layout** — scope dropdowns on the first row, employee + dates (+ times) on the second, remaining inputs on the third — with removable **active-filter chips** and a **Reset** action (`x-reports.filter-bar` row mode: `scope` / `who` / `refine` slots; `x-reports.filter-chip`).
- KPI tiles with Heroicon-style glyphs (`x-zkteco.stat-card` + `x-reports.icon`)
- Page chrome via `x-reports.page-heading` (violet markets, brand dealers, emerald farms; cyan geo)
- Tables use `x-zkteco.status-chip`; empty result sets use `x-zkteco.empty-state`
- Chart.js charts on Marketing Field (reuses CDN Chart.js from app layout)
- Interactive tables with employee names from local `erp_employees` when synced
- **Employee filter** on Attendance, Android App Analytics, Geo Tracking, Location History, Marketing Field, Dealers, Farms, and all visit pages: searchable combobox (`x-zkteco.typable-combobox`) fed by `App\Services\Reports\ReportEmployeeOptions` — all of local `erp_employees` (keyed by `pin`, falling back to `erp_employee_id` for rows with no pin) **plus** every employee id present in that page's own dataset (pings / attendance requests / visits / farm surveys / party owner+creator ids). Data-only ids are name-resolved via `profilesByPins` when possible, else shown as `Employee #id`. `employee_id` `0` means all employees. On the two geo pages the combobox **narrows to the selected sector / department / designation** (see Master-data filters below).
- **Print** via browser print stylesheet — every report page prints as an SCM-style A4 document: centred company letterhead, title row with an **Applied Filters** box, navy bordered tables with zebra rows and a repeating header, a signature row, and a fixed "Printed by {user} on DD-MM-YYYY HH:mm" audit footer (see Print format below)
- **Full grid / PDF** — every visit and location-history page links to a standalone printable document (`…/grid`) that renders all matched rows with the applied filter summary; print or save as PDF from the browser
- **CSV** download (UTF-8 BOM) from each detail report

## Print format

All printable output — the report pages printed from the browser and the three `…/grid` documents — shares one SCM-style format (`@page`/`@media print` in [`resources/css/app.css`](../resources/css/app.css), plus `x-reports.print-header` and `x-reports.print-signatures`):

- **Letterhead** (page 1): centred `Attendance Automation` with the strapline `Automated attendance and device management`.
- **Title row**: subtitle and generated time on the left (the report name is not printed — it appears only in the audit footer on every page); a bordered **Applied Filters** box on the right, one line per active filter.
- **Tables**: `#0f172a` header with white uppercase labels, `#cbd5e1` cell borders, `#f8fafc` zebra rows; the header repeats on every printed page and rows never split across pages.
- **Signatures**: Prepared By / Reviewed By / Approved By boxes after the content on every report page and grid document; the Reports Hub has no data grid and prints without them.
- **Audit footer** (fixed, repeats on every page): `Attendance Automation — {title}` on the left, `Printed by {user} on DD-MM-YYYY HH:mm` on the right.
- **Page setup**: A4 portrait, `12mm 12mm 16mm 12mm` margins, exact colour printing (`print-color-adjust: exact`); paper is always white with dark ink, even when the screen is in dark mode.
- Grid documents ([`resources/views/reports/grid-document.blade.php`](../resources/views/reports/grid-document.blade.php)) use the same format on screen and on paper; the on-screen action bar is hidden when printing. There is no server-side PDF generation — print or Save-as-PDF from the browser.

## Markets / Dealers / Farms pages

### List pages

Full-width filter bar + KPI strip + master grid (no map):

| Page | Filters | Grid highlights |
|------|---------|-----------------|
| Markets | q, status, division, district, upazila, **zone**, employee | name, code, geography, zone, company/sector (`Name (code)`), phone, address, owner, status, lat/lng |
| Dealers | q, status, market, **zone**, employee | name, phone, market, zone, company/sector (`Name (code)`), owner, status, lat/lng |
| Farms | q, status, market, **zone**, **farm type**, farm category, employee | name, phone, market, zone, company/sector (`Name (code)`), **farm type**, category/capacity, owner, status |

**Farm type vs farm category.** Two different concepts share the word "type", so the UI names them apart:

- **Farm type** — regular farm / model farm / other farm. Captured by the mobile "Add farm" dropdown, stored on
  `mkt_parties.visit_type` (validated `in:regular_farm,model_farm,other_farm`), labelled by
  `App\Support\Marketing\FarmType`.
- **Farm category** — broiler / layer / color. Stored on `mkt_parties.farm_type` (farm) and
  `mkt_farm_surveys.farm_type` (survey).

The internal filter and property keys stay on the column names, so every URL, grid route, CSV and print contract is
unchanged; only the visible labels read "Farm type" / "Farm category". The farm-type filter offers an extra
`none` option that selects rows written before the column existed. On Farm Visits the farm type is resolved through
the farm (`mkt_farm_surveys.party_id → mkt_parties.visit_type`), because the classification belongs to the farm, not
to the survey.

**Expandable grid rows.** Each row on the Farms and Farm Visits grids has a chevron that opens an inline detail
panel — the fields an operator usually opens the record for, plus up to eight photo thumbnails and an
**Open full detail** link. It is driven by `toggleRow()` / `$expandedRows` on the Livewire component, and the panel
content (`$row['detail']`) is built in the report query from already-loaded relations, so expanding a row costs no
extra query. Anything not in the panel is one click away on the full detail page.

**Zone / Company / Sector columns** read the values stored on the row (`zone_name`, `company_name`, `sector_name`, `sector_code`), posted by the mobile app alongside the ids. There is no org master to join against — it was dropped in `2026_10_02_100000_remove_marketing_org_master` when company and sector became the officer's own pickers.

- A row written before `company_name` / `sector_name` existed shows `—` for those two rather than a bare id. `zone_name` has been stored since the columns were introduced, so zone always reads.
- **Sector code** (`2026_10_27_000001_add_sector_code_to_mkt_tables`) is HRM's portable sector number. The sector cell shows `Name (code)` when it is set, and just the name when it is `null` — a row written before the column existed and not yet backfilled still reads correctly. Both the grid and the CSV carry it; the CSV has a **Sector code** column immediately after **Sector**. Backfill existing rows with `php artisan marketing:backfill-sector-codes --dry-run` then without the flag (see [MARKETING_MOBILE_API.md](MARKETING_MOBILE_API.md#sector-code-backfill)).
- The **Zone** filter dropdown is harvested from the rows themselves, so it is populated on any database. `0` means all. It is present on all three list pages; on Markets it sits alongside the division / district / upazila geography filters.

### Visit pages

Layout: **full-width Trail map** → filter bar → **Visit trail** table (same pattern as Geo Tracking Ping trail). One query `build()` feeds both `map_points` and rows; Apply refreshes map and grid together.

| Page | Source | Map point fallback |
|------|--------|--------------------|
| Market Visits | `mkt_visits` with `market_id` (or party market) | check-in → check-out → party lat/lng |
| Dealer Visits | visits whose party is `dealer` | same |
| Farm Visits | `mkt_farm_surveys` | linked visit check-in → farm lat/lng |

Visit-page filters: date range, market, employee, free-text search — plus **Zone** (`mkt_visits.zone_id` or party zone) and **Geo** (with/without coordinates) on Market Visits, and **Status**, **Survey type**, **Farm type**, **Zone** (survey `zone` or party/visit `zone_name`), **Geo** on Farm Visits. When more than 120 rows match, the grid shows the first 120 and links to the full-grid document. The filter bar uses the same three-row layout (scope / who + when / refine) with active-filter chips and Reset.

Map JS: `window.reportMaps.initGeo(points, { elementId, fillColor, strokeColor, lineColor })` in [`resources/js/report-maps.js`](../resources/js/report-maps.js). Default `elementId` remains `geoTrackingMap` for Geo Tracking.

#### Farm visit "view details" drawer — one field list with the print page

The drawer opened from **View details** on `/reports/farms/visits` must be a complete view of the
visit, not a summary. Both it and `reports.farms.visits.print` render
[`app/Support/Reports/FarmVisitReportFields.php`](../app/Support/Reports/FarmVisitReportFields.php):

- `header()` — Survey ID, Farm code, Survey date, Status (the print page's "Applied Filters" box).
- `sections()` — Identity, Flock, Shed, Ratings (1-5), Diseases/Problems/Remarks, with the printed
  labels verbatim and a `long` flag for free text that needs the full drawer width.
- `labels()` / `flat()` — every label / flat `Label: value` pairs (parity test + copy payload).

**Adding a field:** add it to `sections()` (or `header()`) once. The print page and the drawer both
pick it up, and `FarmVisitReportDrawerTest` fails if the drawer payload stops matching the print
labels. Never add a hand-written `<tr>` to the print template or a new block to the drawer — that is
how the two lists drifted apart the first time (the drawer showed 8 values while the print page
showed 40).

The drawer is Alpine-bound (`detail = Js::from($rowDetail)`), so its data must travel in that
payload; do not make opening it a Livewire round-trip. Its footer carries **Copy details**, **Open
full record**, **Google Maps** and **Print** — the last opens the current visit's print page in a new
tab. `detail.sections` / `detail.header` are what the template loops over; `detail.fields` remains
only for the inline row expander (`x-reports.farm-visit-quick-detail`).

New Tailwind utilities are used in the drawer, so a deploy that changes it needs
`npm ci && npm run build` alongside the usual cache clears.

## Location History

`/reports/location-history` (`UserLocationHistoryPage` + `UserLocationHistoryQuery`) replays `mobile_location_pings` per user:

- Filters: date range (defaults to today), **time-of-day range** (`whereTime` on `captured_at`), employee combobox, `source` (`foreground` / `background` / `fcm_wake` / `manual`), max accuracy (m), address search, plus the **master-data filters** (sector / department / designation / device — see Master-data filters below).
- Trail map: `window.reportMaps.initTrail(points, { elementId })` draws one chronological polyline **per employee** (green `S` start pin, red `E` end pin, numbered ping markers, palette color per user).
- KPIs: pings shown/matched, users, average accuracy, first/last seen.
- Ping grid, CSV export, and `…/grid` full-row print/PDF document.

## Geo Tracking presence

The Geo Tracking page (`/reports/geo-tracking`) includes:

1. **Employee combobox** (`x-zkteco.typable-combobox`) from local `erp_employees` (PIN + name, `erp_employee_id` when pin is empty) plus every employee id with location pings or an enabled FCM token — employees missing from master data still appear with resolved names or `Employee #id`. Option rows show name, PIN, and designation. `employee_id` `0` means all employees. The list **narrows to the selected sector / department / designation / device** (see Master-data filters below), a selected employee outside the narrowed list is cleared automatically, and an empty list renders an explicit empty-state line instead of a blank dropdown.
2. **Master-data filters** — Sector, Department, Designation, and Device typing-supported dropdowns in the filter bar (see below).
3. **Live app presence** board (nested Livewire, `wire:poll.30s`) with three columns: Online, Background, Offline. The board always reflects the full workforce — it is a separate component and does not consume the page filters.

Main layout: **Trail map** (3/5) and **Employee activity** (2/5) panels side by side on `xl` screens; the activity panel is height-matched to the map panel and its table scrolls vertically inside the panel. The **Ping trail** table below is capped to the same height and scrolls vertically inside its panel; both tables print their full rows on paper.

Presence is inferred from the **latest** `mobile_location_pings` row per employee. Roster = FCM tokens with `geo_tracking_enabled` **plus** anyone who pinged in the last 24 hours. Machine iClock heartbeats and `mobile_fcm_tokens.last_seen_at` are **not** used.

| State | Rule | Config (defaults) |
|-------|------|-------------------|
| **Online** (app in use) | last ping age ≤ `online_seconds` **and** `source=foreground` | `ZKTECO_GEO_PRESENCE_ONLINE_SECONDS` = 720 (2× 5 min foreground interval) |
| **Background** | last ping age ≤ `background_seconds` and not Online (`source` in `background` / `fcm_wake`, or stale foreground still inside this window) | `ZKTECO_GEO_PRESENCE_BACKGROUND_SECONDS` = 2100 (~2× 15 min WorkManager) |
| **Offline** | else, including never pinged | duration label `never` when there is no ping |

Durations: `now − last_ping` labeled “seen / last ping”. Selecting a presence row sets the employee dropdown and refreshes the map. No Android contract change is required.

## Master-data filters (geo pages)

Both geo pages (`/reports/geo-tracking` and `/reports/location-history`) filter pings by ERP master data. The filter bar stacks three full-width rows — **scope** (Sector, Department, Designation, Device), **who + when** (Employee, date range, time range), **refine** (source, accuracy, address) — plus active-filter chips and a Reset that restores the mount defaults:

- **Sector**, **Department**, **Designation** — typing-supported comboboxes (`x-reports.master-data-combobox` → `x-zkteco.typable-combobox`, click to browse or type to narrow) fed by `erp_sectors`, `erp_departments`, `erp_designations` (`GeoMasterDataFilterService::sectorOptions()/departmentOptions()/designationOptions()`). The Designation list narrows to the selected Department, and changing the Department resets the Designation selection (designations belong to a department).
- **Device** — typing-supported combobox of the distinct non-empty `mobile_location_pings.device_id` values.
- Resolution: `mobile_location_pings.employee_id` stores the ERP **pin** (or `erp_employee_id` when the employee has no pin) with no FK, so `GeoMasterDataFilterService::matchingEmployeeIds()` resolves the matching `erp_employees` rows for the selected sector/department/designation and collects **both** their `pin` and `erp_employee_id`; the ping query then applies `whereIn('employee_id', …)`. The Device filter matches `mobile_location_pings.device_id` directly. A master-data selection that matches no employee yields zero pings.
- Filters AND together with the existing filters (employee, source, time-of-day, accuracy, address). Changing a master-data filter — including Department resetting Designation — reloads the employee list and **clears a selected employee or device that is no longer offered**, so the combobox label, option list, and report stay consistent instead of silently yielding zero rows. An employee picked explicitly (presence board, activity table) is kept until the next master-data change.
- One filter set drives everything on the page: KPIs, trail map, employee activity, ping trail, CSV export, and the `…/grid` full-grid/PDF document (the grid link carries the filter query string; `ReportGridPrintController::locationHistory` whitelists the four keys).
- The employee combobox narrows to the selected master data (`ReportEmployeeOptions::all($extraPins, $masterData)`), so only employees of the chosen sector/department/designation — or, when a device is selected, only employees with location pings from that device — are pickable. Ping-only ids outside the selection are hidden while a master-data filter is active, and a zero-option list shows an explicit empty state.
- The live presence board on Geo Tracking is a self-contained component and intentionally ignores these filters — it always shows the full workforce.

## Geo Tracking map

The Trail map uses the **Google Maps JavaScript API** (not Leaflet/OpenStreetMap). Markers and polylines come from `map_points` (same filters as the ping table: date range, employee, max accuracy).

Resolve the Maps JavaScript API key in this order:

1. `GOOGLE_MAPS_API_KEY` in `.env` (`config('services.google.maps_key')`)
2. Super Admin **`/zkteco-ks.php`**, stored as `web.google.maps_key` in `mobile_app_endpoint_configs` (`path_or_value`)

GitHub apply does **not** copy `.env`. The Android `GET /api/v1/mobile/app-config` payload never includes this key. Restrict the key in Google Cloud to Maps JavaScript API and HTTP referrers (`https://attendance.ciphercall.dev/*` and any local hosts).

After apply (php-fpm keeps old opcode until a **new** PHP path runs `opcache_reset`):

1. Open **`/zkteco-ks.php` only** (Super Admin). Do **not** open `/settings/mobile-app-api`, `/zkteco-maps-key.php`, `/zkteco-gmaps.php`, or `/zkteco-mk.php` first — those paths are already cached in php-fpm.
2. Paste the Maps key and save
3. Open `/reports/geo-tracking` (or any marketing visit page) and hard-refresh

If the key is still missing, the map canvas shows the missing-key message **inside** the map element (not only under it).

## Mobile parity notes

| Attandance_App screen | Web report |
|-----------------------|------------|
| Attendance History / Full Report | Attendance Report |
| Check-in device registration | Android App Analytics device roster |
| Geo Tracking | Geo Tracking Report |
| Farm & Dealer hub (overview) | Marketing Field Report |
| Markets list | Markets, Dealers and Farms → Markets |
| Market visits | Markets, Dealers and Farms → Market Visits |
| Dealers list | Markets, Dealers and Farms → Dealers |
| Dealer visits | Markets, Dealers and Farms → Dealer Visits |
| Farms list | Markets, Dealers and Farms → Farms |
| Farm visit reports | Markets, Dealers and Farms → Farm Visits |

Out of scope (other backends): face enrollment master data (HRM), leave, payslips, sales, vehicles.

## Permissions

Seeded via `PermissionSeeder` from [`config/permissions.php`](../config/permissions.php):

- `reports.hub.view`
- `reports.attendance.view`
- `reports.android.view`
- `reports.geo.view`
- `reports.marketing.view`
- `reports.markets.view`
- `reports.dealers.view`
- `reports.farms.view`

Super Admin receives all permissions automatically.

## Ops

After deploy, ensure permissions are seeded:

```powershell
docker compose -p attendance exec api php artisan db:seed --class=PermissionSeeder --force
```

Open locally: `http://127.0.0.1:8111/reports`
