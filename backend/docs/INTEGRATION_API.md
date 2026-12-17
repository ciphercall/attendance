# Cross-Domain Integration API

Last updated: July 6, 2026

This document describes the **public integration API** exposed by `attendance-automation` for external apps such as `HRM frontend`.

Full route map: [API_COMPATIBILITY.md](API_COMPATIBILITY.md)

## Purpose

Allow a frontend or service on another domain to manage:

- employee attendance requests
- attendance devices
- ZKTeco dashboard data (stats, access events, door status, users, raw logs)
- ZKTeco device user registration and sync

## Base URL

| Environment | URL |
|-------------|-----|
| Local Docker | `http://127.0.0.1:8111` |
| Production | Your deployed zkteco app URL |

All paths below are relative to `{base}/api`.

## Authentication

**Current behaviour (temporary):** attendance and ZKTeco integration routes are **public** — no JWT or session required.

Controlled by:

```env
INTEGRATION_API_PUBLIC=true
```

Admin routes (`/api/v1/users`, roles, SMS, supervisor assignments in this app, etc.) still require JWT.

**Security note:** enable network-level restrictions or add auth middleware before exposing this API on the public internet.

## CORS

Configure allowed frontend origins:

```env
CORS_ALLOWED_ORIGINS=http://127.0.0.1:5173,http://localhost:5173,https://hrm.ciphercall.dev,https://scm.ciphercall.dev
CORS_ALLOWED_ORIGIN_PATTERNS=#^https://.*\.trycloudflare\.com$#
```

The `trycloudflare.com` pattern allows HRM Vite (`:5173`) to call the zkteco API through a Cloudflare quick tunnel without listing a new origin on every tunnel restart.

Preflight: `OPTIONS /api/v1/attendance-requests` (and other `api/*` paths).

## ERP enrichment

Employee names and sector labels are resolved via `hrm` when `ERP_API_ENABLED=true`. Resolution order for attendance request rows:

1. **ERP by PIN** — batch lookup using device PIN as candidate employee id
2. **`resolve-pin`** — `GET /api/v1/integration/zkteco/resolve-pin/{pin}` on hrm (FaceRegistrationAndroid mapping, `emp_id`, or numeric id). Tokenless when hrm `INTEGRATION_PUBLIC_MASTER_DATA` is on (route name `integration.zkteco.resolvePin`).
3. **`zkteco_device_users`** — device-synced name when ERP still has no match
4. **ERP by mapped `employee_id`** from device user row — designation/department
5. **ERP by name** — exact sector-scoped name match
6. **`Employee #{pin}`** — final fallback for name; designation/department remain `—` if not in ERP

Partial ERP profiles (name only) continue through the chain until designation and department are filled.

**Integration API vs Livewire UI:** the public integration API (`AttendanceRequestIntegrationService`) uses the **service token** from `ERP_API_TOKEN` / `config('erp.token')`. The zkteco Livewire Attendance Requests page uses the **bridged ERP session token** from web login. Both call the same `AttendanceRequestGridPresenter`, but HRM and other integration clients only receive enriched names/metadata when `ERP_API_ENABLED=true` and `ERP_API_TOKEN` is set on the zkteco server. Session-only ERP auth is not available on public integration routes.

```env
ERP_API_ENABLED=true
ERP_API_TOKEN=your-service-token
ERP_BASE_URL=http://127.0.0.1:8003
```

See [ERP_INTEGRATION.md](ERP_INTEGRATION.md).

## Public endpoints

### Attendance requests

| Method | Path | Notes |
|--------|------|-------|
| GET | `/v1/attendance-requests` | Filters: `employeeId`, `sectorId` (or `sector_id`), `designation`, `department`, `status`, `deviceType`, `from`/`to` (or `date_from`/`date_to`), `attDate`, `limit` |
| POST | `/v1/attendance-requests` | Create manual request |
| GET | `/v1/attendance-requests/{id}` | Single row |
| POST | `/v1/attendance-requests/{id}/supervisor-decision` | Body: `{ decision, remarks? }` |
| POST | `/v1/attendance-requests/{id}/hr-decision` | Body: `{ decision, remarks? }`; HR approve checks device registry |

**Response shape (list/show):**

```json
{
  "message": "Attendance requests fetched successfully.",
  "data": [{
    "id": 1,
    "employee": { "id": 42, "name": "Jane Doe", "designation": "Manager", "department": "HR" },
    "sector": { "id": 5, "name": "Head Office" },
    "attDate": "2026-06-20",
    "requestedInTime": "2026-06-20 08:05:00",
    "requestedOutTime": "2026-06-20 17:10:00",
    "workflowStage": "Awaiting HR",
    "deviceApproval": { "eligible": true, "message": "" },
    "canSupervisorAct": false,
    "canHrApprove": true,
    "canHrReject": true,
    "status": "pending"
  }],
  "meta": { "total": 1, "current_page": 1, "last_page": 1, "per_page": 25 }
}
```

### Team attendance BFF (HRM)

Requires `Authorization: Bearer {user JWT}` — no service-token fallback.

| Method | Path | Notes |
|--------|------|-------|
| GET | `/v1/getsectorlisturl` | Proxies ERP sector list |
| GET | `/v1/empfacility` | Proxies ERP employee facilities |
| GET | `/v1/team-attendance-details` | Proxies ERP team grid + merges local `new_attendance_requests`. Query flag `include_placeholders=0` (used by HRM callers) skips placeholder employees/profile lookups so the payload stays the HRM roster; full-page reads also keep the GPS accuracy ping scan bounded, preserve ERP pagination totals, and recount summaries using HRM's non-working rules |

Full contract: [TEAM_ATTENDANCE_DETAILS_PARITY.md](TEAM_ATTENDANCE_DETAILS_PARITY.md).

Consumers: `hrm` now calls this endpoint server-to-server for both the
single-employee detail proxy (`GET /api/v1/team-attendance-details-zkteco`) and the attendance
history report overlay (`TeamAttendanceOverlayClient`, explicit `employee_ids` +
`include_placeholders=0`); neither needs a queue or `.env` change on Plesk. The sweep
`attendance:mirror-mobile` remains available for HRM-side mirroring where a scheduler runs.

### Sector attendance (public, no JWT)

| Method | Path | Notes |
|--------|------|-------|
| GET | `/v1/sector-attendance` | **Required:** `sector_id` (exists in `erp_sectors`), `start_date` + `end_date` (aliases: `from`/`to`). Returns **all** employees of the sector with their daily in/out records for the date range. No middleware, no JWT. |

**Consumers:** the `HRM frontend` attendance-write page (`/attendance-write`) pre-fills its daily grid from this endpoint through `src/services/integration/SectorAttendanceIntegrationService.js` (punch time, device and GPS lat/lng per employee; unpunched employees default to `Absent` on that page). The call is read-only. Attendance writes now exist in **both** stores: the Android app posts self punches to `hrm`, while terminal punches and every mirrored mobile day live in this database.

**HRM punch overlay (mobile app).** The Android app posts self punches to `hrm`
(`POST /api/v1/mobile/attendance-requests`); HRM is the primary mobile receiver. Each stored day is
mirrored into this app with `POST /api/v1/integration/mobile-attendance-day` (cross-domain, no auth guard;
span merge: earliest in / latest out, idempotent), and a `self_punch` day that lands here first is pushed
back to HRM the same way by `attendance:mirror-mobile`.

**Mirror sweep window.** `attendance:mirror-mobile` retries outbox rows (`mirrored_at` null or older than
`updated_at`) from the last **30 days**; dispatch failures older than that window strand permanently unless
rescued. Run `attendance:mirror-mobile --all` (optionally `--dry-run`) as a one-off backfill — HRM intake
dedupes by employee+day and stamps `mirrored_at` on unchanged days, so re-posting is idempotent. The
schedule is registered unconditionally (the command warns and no-ops when integration is unconfigured) so a
missing `INTEGRATION_SERVICE_TOKEN` is visible in logs instead of silently disabling the sweep. Rows rebuilt
by `zkteco:repair-attendance-requests` re-enter the sweep via their bumped `updated_at`. Known follow-up:
ZKTeco out-only punches (`in_out_status=1` with no check-in) never create a day row here, unlike Hikvision —
confirm with operations before promoting them. Production deploys via the Plesk server's CI/CD pipelines
(push to `main`); run backfills there, not via Docker bundles (local-only now).
`App\Services\Attendance\SectorAttendanceService` still merges
`ErpApiClient::fetchMobileAttendanceRequests()` (`GET /api/v1/integration/attendance-requests-bulk`
on `hrm`) so a day that exists only in HRM stays visible. Rules:

- The local row stays machine-truth: a terminal `check_in`/`check_out` is never replaced by an HRM punch.
- An HRM punch only fills a side the local row does not have.
- A day that exists **only** in HRM is appended as its own entry (`source: "erp"`), so a mobile-only day is visible.
- The ERP read is chunked (≤ `ERP_SECTOR_EMPLOYEE_BATCH_LIMIT`), cached for `ERP_API_CACHE_TTL` and fails soft:
  an unreachable HRM leaves terminal punches untouched rather than erroring the grid.

**GPS redaction.** This route needs no JWT, so punch coordinates are only returned when the request carries a
non-empty `Authorization: Bearer` token. Without one, every punch keeps its `time` but returns `lat`/`lng`/
`address`/`gps_source`/`gps_captured_at`/`gps_accuracy_m` as `null` and sets `gps_redacted: true`. Client code
should render the stored address or a "GPS restricted" hint in that case.

**Response shape:**

```json
{
  "success": true,
  "message": "Sector attendance retrieved successfully.",
  "data": [{
    "employee_id": 101,
    "emp_id": "E-101",
    "pin": 101,
    "name": "John Doe",
    "designation_name": "Supervisor",
    "department_name": "Farm",
    "sector_id": 7,
    "sector_name": "Layer Farm",
    "attendance": [{
      "date": "2026-10-01",
      "attendance_type": "present",
      "request_type": "self_punch",
      "request_type_label": "Self Punch",
      "device_type": "android",
      "device_identifier": "android-abc",
      "face_verified": true,
      "status": "approved",
      "check_in": {
        "time": "2026-10-01 09:02:13",
        "lat": 23.8103,
        "lng": 90.4125,
        "address": "Gulshan, Dhaka",
        "icon": "login",
        "icon_color": "#16a34a",
        "attendance_type": "present",
        "request_type": "self_punch",
        "gps_source": "attendance_row",
        "gps_captured_at": null,
        "gps_accuracy_m": null
      },
      "check_out": {
        "time": "2026-10-01 18:05:44",
        "lat": 23.8103,
        "lng": 90.4125,
        "address": "Gulshan, Dhaka",
        "icon": "logout",
        "icon_color": "#dc2626",
        "attendance_type": "present",
        "request_type": "self_punch",
        "gps_source": "attendance_row",
        "gps_captured_at": null,
        "gps_accuracy_m": null
      }
    }]
  }],
  "meta": { "sector_id": 7, "sector_name": "Layer Farm", "start_date": "2026-10-01", "end_date": "2026-10-06", "total_employees": 1, "total_records": 1 }
}
```

**Notes:**

- `check_in` / `check_out` are `null` when that punch time is missing; employees with no records in range are still listed with `attendance: []`.
- Icons use the app's Lucide-style icon names (`login` / `logout`) with the map-trail colors (green `#16a34a` for check-in, red `#dc2626` for check-out).
- `attendance_type` is the derived day status (`present` when a punch row exists); `request_type` is the punch source (`self_punch`, `zkteco_daily_span`, `manual_attendance`, `punch_correction`) — both are included on each in/out.
- Machine (`zkteco`) punches carry no GPS. When the daily row has no `lat`/`lng`, the nearest `mobile_location_pings` capture within ±120 minutes of the punch is attached (`gps_source: "location_ping"`, plus `gps_captured_at` and `gps_accuracy_m` from the ping).

### Mobile Android attendance (employee_attendance app)

Public routes for the Flutter `Attandance_App`. **No JWT** — the app authenticates against `hrm` separately and passes the canonical `employees.id` as `employee_id`.

| Method | Path | Notes |
|--------|------|-------|
| GET | `/v1/mobile/attendance-requests` | **Required:** `employee_id` (integer). Optional: `status`, `from`, `to`, `attDate` (single day), `limit`. Returns **all** device types (`zkteco`, `android`, `mixed`) — no android-only filter. **Merges** duplicate same-day rows (earliest in, latest out). Unique index on `(employee_id, request_date)`. |
| POST | `/v1/mobile/attendance-requests` | Self-punch check-in/out; updates the **same employee/day row** if a machine (`zkteco_daily_span`) punch already exists |

**Dual-device same day (July 9, 2026):** Machine ADMS and Android self-punch share one `new_attendance_requests` row per employee/date. Android out after machine in sets `requested_out_time` on that row and may set `device_type=mixed`. The Flutter app treats this ZKTeco list as primary and merges HRM JWT rows for display.

**List response:**

```json
{
  "message": "Attendance requests fetched successfully.",
  "records": [{
    "id": 1,
    "attDate": "2026-07-01",
    "requestType": "self_punch",
    "deviceType": "android",
    "requestedInTime": "2026-07-01 09:05:00",
    "requestedOutTime": null,
    "lat": 23.81,
    "lng": 90.41,
    "address": "Gulshan",
    "status": "requested",
    "workflowStage": "Awaiting Team Leader",
    "supervisorStatus": "pending",
    "hrStatus": "pending",
    "createdAt": "2026-07-01 09:05:12"
  }]
}
```

**Submit body (check-in example):**

```json
{
  "employee_id": 123,
  "direction": "in",
  "requestedInTime": "2026-07-01T09:05:00.000",
  "lat": 23.81,
  "lng": 90.41,
  "address": "Gulshan, Dhaka",
  "requestType": "self_punch",
  "deviceIdentifier": "android-abc123",
  "deviceName": "Android Attendance App",
  "deviceModel": "Android 14",
  "deviceVendor": "Android"
}
```

Face registration remains on `hrm` (`POST /api/v1/mobile/face-registration` with JWT).

### Attendance devices

| Method | Path | Notes |
|--------|------|-------|
| GET | `/v1/attendance-devices` | Enriched device registry |
| POST | `/v1/attendance-devices/{id}/approve` | Body: `{ sectorId }` or `{ sector_id }` |
| POST | `/v1/attendance-devices/{id}/reject` | |
| DELETE | `/v1/attendance-devices/{id}` | Sets status `ignored` |

### ZKTeco

All routes under `/zkteco/*` — see [API_COMPATIBILITY.md](API_COMPATIBILITY.md).

**HRM frontend response shapes** (integration presenter):

| Endpoint | Key fields |
|----------|------------|
| `GET /zkteco/stats` | `today_events` (alias of `access_today`), `total_users` (alias of `users`), plus existing dashboard stats |
| `GET /zkteco/access-events` | `{ events: [], current_page, last_page, per_page, total }` |
| `GET /zkteco/device-status` | `{ states: [], ...pagination }` — accepts `sn` or `device_sn` |
| `GET /zkteco/users` | `{ users: [], ...pagination }` — filters: `device_sn`, `sync_status`, `search` |
| `GET /zkteco/raw-logs` | `{ data: [], ...pagination }` — accepts `sn` or `device_sn`, `search` |
| `GET /zkteco/registration-options` | `{ sectors: [], devices: [] }` flat device list with `deviceIdentifier`, `sectorId`, `label` |
| `GET /zkteco/employee-options` | `{ employees: [{ label, currentDeviceIdentifier?, ... }] }` — query `sectorId`, `q` (alias of `term`) |
| `GET /zkteco/device-users-list` | `{ users: [], ...pagination }` |
| `GET /zkteco/registration-stats` | `total_users`, `pending_commands`, `sent_commands`, `acked_commands` |
| `GET /zkteco/command-status/{device_sn}/{pin}` | `{ summary: { pending, sent, acked, failed }, commands: [] }` |
| `POST /zkteco/register-user` | Body: camelCase `sectorId`, `employeeId`, … — response `{ user: { device_sn, pin, sync_status, ... } }` |
| `DELETE /zkteco/device-users/{id}` | Idempotent: queues device delete and soft-removes local row. Missing or already soft-deleted users return `200` with `{ message, already_absent: true }` (no `ModelNotFoundException`). |
| `PUT /zkteco/device-users/{id}` | Returns `404` with `already_absent: true` when the row is missing or soft-deleted. |

### Android mobile app config (Attandance_App)

| Method | Path | Notes |
|--------|------|-------|
| GET | `/v1/mobile/app-config` | Public. Returns `bases`, `endpoints`, `features`. Cached with ETag. |
| GET | `/v1/mobile/geo-location` | Query: `employee_id`, `from`, `to`, `limit` |
| POST | `/v1/mobile/geo-location` | Body: `employee_id`, `lat`, `lng`, `address`, `captured_at`, `source` |

`source` is stored as sent by Attandance_App (`foreground`, `background`, `fcm_wake`, …). Reports → Geo Tracking infers **online / background / offline** from the latest ping per employee (age + `source`). This is a server-side board only — **no new Android contract**. Do not use iClock heartbeats or `mobile_fcm_tokens.last_seen_at` for that board. Thresholds: `ZKTECO_GEO_PRESENCE_ONLINE_SECONDS` (default 720) and `ZKTECO_GEO_PRESENCE_BACKGROUND_SECONDS` (default 2100). See [REPORTS.md](REPORTS.md).
| POST | `/v1/mobile/fcm-token` | Register FCM token for geo wake |

### Farm & Dealer marketing (Attandance_App)

Public mobile API under `/v1/mobile/marketing/*` for markets, parties (dealer/farm/…), visits, farm surveys, follow-ups, and multi-photo WebP attachments. Feature flag: `feature.marketing.enabled`. Contract: [MARKETING_MOBILE_API.md](MARKETING_MOBILE_API.md).

| Method | Path | Notes |
|--------|------|-------|
| GET/POST | `/v1/mobile/marketing/markets` | Market list / create |
| GET/POST | `/v1/mobile/marketing/parties` | Parties; POST requires `employee_id` |
| GET/PUT | `/v1/mobile/marketing/parties/{id}` | Show / update (+ optional nested products) |
| GET/POST | `/v1/mobile/marketing/visits` | Visits; nested products optional |
| PUT | `/v1/mobile/marketing/visits/{id}` | Check-out / complete |
| GET/POST | `/v1/mobile/marketing/farm-surveys` | Nested `metrics[]` |
| GET/POST | `/v1/mobile/marketing/followups` | Follow-ups |
| PUT | `/v1/mobile/marketing/followups/{id}` | Status update |
| GET/POST/DELETE | `/v1/mobile/marketing/attachments` | Multipart `photos[]` → WebP |

Admin UI: save the web-only Google Maps key at **`/zkteco-ks.php`** (`web.google.maps_key` in `mobile_app_endpoint_configs`). That value is **not** included in this Android config JSON. After a GitHub apply, open `/zkteco-ks.php` only — do not open `/settings/mobile-app-api`, `/zkteco-maps-key.php`, `/zkteco-gmaps.php`, or `/zkteco-mk.php` first.

**Outbound geo wake (optional):** `php artisan zkteco:geo-fcm-wake` sends FCM HTTP v1 data messages `{ "type": "geo_wake" }` to tokens with `geo_tracking_enabled=true`. Enable with:

```env
GEO_FCM_WAKE_ENABLED=true
FIREBASE_CREDENTIALS=/var/www/html/storage/app/firebase-adminsdk.json
FIREBASE_PROJECT_ID=attendance-app-android
GEO_FCM_WAKE_INTERVAL_MINUTES=5
```

Place the Firebase Admin SDK private-key JSON at that path inside the `api` container storage volume (`docker cp` into `attendance-api-1` when using the local Docker stack). Do not commit the JSON. When `GEO_FCM_WAKE_ENABLED=true`, the scheduler runs `zkteco:geo-fcm-wake` on that interval. Use `--pretend` to count eligible tokens without sending.

## Frontend consumer (HRM frontend)

Integration calls live in:

```
HRM frontend/src/services/integration/
```

Env:

```env
VITE_ATTENDANCE_API_URL=http://127.0.0.1:8111
VITE_BACKEND_URL=http://127.0.0.1:8003
```

- `VITE_ATTENDANCE_API_URL` → zkteco backend (attendance + ZKTeco)
- `VITE_BACKEND_URL` → hrm (login, sectors, supervisor assignments, Android faces)

The attendance-write page additionally consumes the public sector attendance endpoint:

- `GET /api/v1/sector-attendance?sector_id&start_date&end_date` — punch pre-fill for `/attendance-write` (`src/services/integration/SectorAttendanceIntegrationService.js`); saves go to `hrm` `POST /api/v1/attendance/upsert`.

## Verification

```powershell
# from attendance-automation
docker compose -p attendance exec api php artisan test --filter=PublicIntegrationApiTest

curl http://127.0.0.1:8111/api/zkteco/stats
curl http://127.0.0.1:8111/api/v1/attendance-requests?limit=5
```
## Sales / POS on the mobile app (December 3, 2026)

The sales report and the POS Invoice / POS Challan screens are no longer served
by the sales host directly. They are **HRM routes**, so that HRM roles and
permissions can govern them:

| App-config key | Backend | Path |
| --- | --- | --- |
| `sales.persons` | hrm | `/api/v1/mobile/sales/persons` |
| `sales.person.report` | hrm | `/api/v1/mobile/sales/person/{employeeId}/sales` |
| `sales.pos.sectors` | hrm | `/api/v1/mobile/sales/pos/sectors` |
| `sales.pos.categories` | hrm | `/api/v1/mobile/sales/pos/categories` |
| `sales.pos.orders` | hrm | `/api/v1/mobile/sales/pos/orders` |
| `sales.pos.order` | hrm | `/api/v1/mobile/sales/pos/orders/{id}` |

`MobileAppEndpointConfigSeeder` publishes these; the older `sales.personSales`
row stays so installed builds that still call the sales host keep working.

This application's own mobile surface is unchanged â€” it owns attendance, not
sales. Access to the sales screens is decided by HRM permissions
(`salesOrder.read`, `salesOrder.create`, `posOrder.read`) plus a sales scope;
see `hrm/docs/MOBILE_SALES_POS_PROXY.md`.