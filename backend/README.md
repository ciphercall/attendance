# Attendance Automation — backend

Unified Laravel 13 monolith for Attendance Automation across ZKTeco ADMS
terminals, Hikvision PushSDK terminals (DS-K1T343 MinMoe) and the Android app,
with a Blade + Livewire frontend and API support for external apps and devices.

Device integration references: [`docs/ZKTECO_ACCESS_CONTROL.md`](docs/ZKTECO_ACCESS_CONTROL.md),
[`docs/HIKVISION_PUSH_SDK.md`](docs/HIKVISION_PUSH_SDK.md),
[`docs/DEVICE_USER_SYNC.md`](docs/DEVICE_USER_SYNC.md).

Deployment (images, compose stack, fleet wiring) lives outside this directory in
[`../deploy/`](../deploy/README.md). Nothing here is deployment-specific: every
runtime knob is an environment variable.

## Documentation

- [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md) — running the app, container
  topology, and device-facing deployment notes.
- [`docs/DATA_LIFECYCLE.md`](docs/DATA_LIFECYCLE.md) — telemetry retention,
  prune/reclaim, repair-before-delete.
- [`docs/DEVICE_USER_SYNC.md`](docs/DEVICE_USER_SYNC.md) — cross-device user
  sync, incremental vs forced runs, active-only scope, device-first sync,
  Hikvision diagnosis.
- [`docs/EMPLOYEE_DEVICE_LIFECYCLE.md`](docs/EMPLOYEE_DEVICE_LIFECYCLE.md) —
  HRM approve/terminate → device add/delete contract, per-device report and
  reasons, pending-device retries.
- [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) — application layers, module
  scope, ZKTeco/Hikvision stacks.
- [`docs/REPORTS.md`](docs/REPORTS.md) — report catalogue and the shared print
  format.
- [`docs/INTEGRATION_API.md`](docs/INTEGRATION_API.md) — public cross-domain API
  contract.

## Kept module scope

- Machines & Attendance (ZKTeco ADMS, Hikvision PushSDK, Android)
- Cross-device user sync: ERP-vs-device roster comparison, per-employee
  per-device status from the device command rows, bulk sync with a progress bar,
  and face/fingerprint harvest propagated within the same vendor and model
  (PIN/card/password cross every vendor) — see `docs/DEVICE_USER_SYNC.md`
- Reports (attendance punches, Android analytics, geo trails + per-user location
  history, Farm & Dealer, Markets/Dealers/Farms lists + visits; visit/location
  pages include full-grid print/PDF document views)
- User & Admin
- Settings
- Mobile public API (attendance, geo, FCM, Farm & Dealer marketing)
- Shared core support needed by these modules

## Runtime architecture

- Laravel 13 monolith on PHP 8.3, Postgres, Redis
- Blade + Livewire pages for the web UI, Vite for assets
- API compatibility groups:
  - `/api/v1/*` (mobile app + cross-domain integrations)
  - `/api/zkteco/*` (dashboard API)
  - `/api/health` (unauthenticated liveness probe, no DB touch)
  - `/iclock/*` (ZKTeco ADMS push protocol)
  - `/iot/*` (Hikvision PushSDK / OTAP)
  - `/hikvision/*` (Hikvision PushSDK alias)
- Container topology (see [`../deploy/`](../deploy/README.md)):
  - `web` (nginx), `api` (php-fpm), `queue` (`queue:work`), `scheduler`
    (`schedule:work`, started by default — almost all of the app's maintenance
    work is scheduled), plus a stack-local `redis`
  - the database is an external Postgres the deployment provides; this
    repository ships no database container

## Quick start (local development)

1. `cp .env.example .env`
2. Fill in `APP_KEY` (`php artisan key:generate`), `JWT_SECRET`
   (`openssl rand -hex 32`) and the Postgres/Redis connection values.
3. `composer install`
4. `npm ci && npm run build` — assets are required outside `php artisan serve`
   unless you run `npm run dev` alongside.
5. `php artisan migrate --seed`
6. `php artisan serve` — the app is on `http://127.0.0.1:8111`.

For the maintenance work (retention prune, attendance repair, device retries,
event pulls) run `php artisan schedule:work` and `php artisan queue:work` in two
more terminals.

## Cross-domain integration API

External apps (e.g. `HRM frontend`) can manage attendance requests, devices, and
ZKTeco features via **public** JSON endpoints on the same paths as before:

- `/api/v1/attendance-requests*`
- `/api/v1/attendance-devices*`
- `/api/zkteco/*`

Configure:

```env
INTEGRATION_API_PUBLIC=true
ERP_API_ENABLED=true
ERP_API_BASE_URL=http://127.0.0.1:8020
ERP_API_TOKEN=<service_jwt_from_hrm>
CORS_ALLOWED_ORIGINS=http://127.0.0.1:5173,https://hrm.ciphercall.dev,https://scm.ciphercall.dev
INTEGRATION_SERVICE_TOKEN=<shared_secret>
INTEGRATION_HRM_BASE_URL=https://hrm.ciphercall.dev
```

Mobile attendance is mirrored in both directions (HRM stays the single mobile
sink, this app keeps a copy):

- `POST /api/v1/integration/mobile-attendance-day` — service-token endpoint
  (`Authorization: Bearer <INTEGRATION_SERVICE_TOKEN>`, never anonymous) that
  mirrors one HRM mobile day here as a span merge (earliest in, latest out).
- `POST /api/v1/mobile/attendance-requests` — unchanged, now also answers an
  `effective` block (`inTime`, `outTime`, `timeAdjusted`, `status`, `warnings`)
  so the app can tell a stored time from a server-clamped one.
- `php artisan attendance:mirror-mobile --days=7 --dry-run` — queues
  `MirrorMobileDayToHrm` for mobile days HRM has not mirrored yet; scheduled
  every 15 minutes (`withoutOverlapping()`) when the token and base URL are set.
  See [docs/API_COMPATIBILITY.md](docs/API_COMPATIBILITY.md) for the exact
  contract.
- `POST /api/v1/integration/employee-device-sync` — HRM reports one employee
  approval/termination; this app adds/deletes that employee on every approved
  device, returns a per-device report and retries offline devices with
  `devices:retry-user-changes`. Contract:
  [docs/EMPLOYEE_DEVICE_LIFECYCLE.md](docs/EMPLOYEE_DEVICE_LIFECYCLE.md).

Full details: [docs/INTEGRATION_API.md](docs/INTEGRATION_API.md)

Farm & Dealer field collection (mobile):
[docs/MARKETING_MOBILE_API.md](docs/MARKETING_MOBILE_API.md)

## Auth and Login

- Web login route: `/login` (session auth).
- Protected web modules use `permission:*` middleware and permission-driven
  navigation.
- API login compatibility:
  - `POST /api/v1/login`
  - `POST /api/v1/a/login` (HRM-compatible alias)
- Current-user endpoint: `GET /api/v1/get-my-info` (returns `permissions` +
  `managed_sector_ids`)
- Cross-app token bridge (this app -> HRM, no HRM code changes): when
  `ERP_AUTH_BRIDGE_ENABLED=true`, login silently authenticates against HRM,
  stores the HRM JWT only in this app's server session, and reports bridge
  status in `erp_auth`.

Example login response (trimmed):

```json
{
  "success": true,
  "token": "<new-app-jwt>",
  "token_type": "bearer",
  "expires_in": 86400,
  "user": { "...": "..." },
  "erp_auth": {
    "bridged": true,
    "status": "ok",
    "message": "ERP token issued and stored in server session."
  }
}
```

For security, the HRM token is not exposed in the API response. On logout the
app performs a best-effort HRM logout and always clears the local HRM session
token.

Default seeded admin (from `database/seeders/DatabaseSeeder.php`):

- Email: `superadmin@gmail.com`
- Password: `ts@87654321`

These are **seed values for a fresh database**. Rotate the password through
*User & Admin → Users* immediately after the first sign-in on any host that is
reachable from outside your own machine, and never reuse them anywhere else.

## UI design system

- Shared tokens and utility classes in `resources/css/app.css` (`ui-*`
  primitives + `zk-*` ADMS-style page layer)
- Reusable Blade components:
  - `resources/views/components/ui/*` — buttons, inputs, flash messages
  - `resources/views/components/zkteco/*` — page shell (`page-header`,
    `panel-card`, `stat-card`, `data-panel`, `modal`, `empty-state`, `pager`,
    `status-chip`, wizard steps)
- App shell: sticky **topbar** (user dropdown + theme toggle) + **collapsible
  accordion sidebar** (`resources/views/components/layout/*`); main content
  constrained to `max-w-[1600px]` via `.app-content`
- All authenticated Livewire pages use `layouts/app` with `app-page` wrappers
  and `zk-*` components (light/dark theme aware)
- Navigation map in `config/navigation.php` (permission-gated parent groups:
  **Markets, Dealers and Farms** with six list/visit leaves; **Master Data** for
  the curated company master and the sync-mirrored ERP records; **Tracking and
  Reports** for hub, attendance, Android analytics, geo, marketing — see
  `docs/REPORTS.md`)
- **Master Data** section (`/masters/*`, `masters.view`): read-only views — the
  curated company master (`mkt_companies`, page at `/masters/companies`) plus
  the sync-mirrored ERP records `erp_sectors`, `erp_departments`,
  `erp_designations` and `erp_employees`. Deliberately no create/edit/delete:
  every row is written by the seeder or by a sync keyed on name, so a hand edit
  would be overwritten or orphaned on the next run. `masters.sync` is a separate
  key so a reporting-only role can browse the master without being able to
  re-run the sync behind it. The ERP Employees grid carries a **Devices** column
  (how many terminals an employee is synced to, and whether any failed) and a
  **Manage device sync** action that deep-links the sync page with that employee
  preselected.
- **Company master** (`mkt_companies`, 93 curated rows): loaded by
  `MarketingCompanySeeder` from
  `database/seeders/data/marketing_companies.json`. `marketing:sync-companies`
  (or *Sync companies* in the profile dropdown, `masters.sync`) fills gaps from
  Sales and is **insert-only** — a name this application already holds is never
  overwritten and nothing is ever deleted, so a curated company's name always
  wins over the same name upstream. Sectors are **not** mirrored: the officer's
  sector picker follows the real `companyId` edge on live Sales sector rows,
  which is why a curated company reports `hasSectors: false`.
- Recovery helper for lost attendance: Super Admin uploads a prior PostgreSQL
  custom-format dump at `/zkteco-du.php`, then
  `php artisan zkteco:recover-attendance-from-dump --force` (or auto-fired after
  `.zkteco-backend-sha` changes) copies missing `requested_in_time` /
  `requested_out_time` from the dump — see `docs/DATA_LIFECYCLE.md`. The command
  needs `pg_dump`/`psql`, which the image ships.

## Access control (HRM parity)

- Spatie roles/permissions on both `web` and `api` guards
- Super-admin override via `Gate::before` (`Super Admin` role or `is_super_admin`
  / `is_admin` flags)
- Canonical permission keys in `config/permissions.php`
- Sector-scoped data via `user_manages_sectors` +
  `App\Services\AccessControlService`
- Shared enforcement in Livewire (`InteractsWithAccessControl`) and API
  controllers (`AuthorizesApiAccess`)
- **Users page** (`/admin/users`, `admin.users.manage`): create/edit users with
  name, email, optional password reset, role assignment (same-named roles synced
  to both `web` and `api` guards), managed sectors, `is_admin` /
  `is_super_admin` flags, and `erp_user_id` / `employee_id` links. Super-admin
  accounts cannot be deleted, deactivated, or self-stripped of the Super Admin
  flag.

Seed permissions and the admin account:

```bash
php artisan db:seed --force
```

## HRM bridge

Sector and employee lookups use `App\Services\Erp\ErpApiClient` (see
`docs/ERP_INTEGRATION.md`). Configure `ERP_API_*` in `.env`. Local
sectors/shifts/HR settings modules were removed; SMS remains local.

Cross-app auth bridge settings:

- `ERP_AUTH_BRIDGE_ENABLED` (`true|false`)
- `ERP_AUTH_LOGIN_PATH` (default `/api/v1/a/login`)
- `ERP_AUTH_LOGOUT_PATH` (default `/api/v1/logout`)
- `ERP_AUTH_TIMEOUT` (seconds)

Attendance Devices sector integration (user-scoped):

- Sector dropdown on `/machines-attendance/attendance-devices` uses the
  logged-in user's bridged HRM session token.
- `/machines-attendance/attendance-requests` shows employee ID, HRM-resolved
  name, sector, date, formatted in/out times, workflow, status, and HR/TL
  actions.
- Required for the live sector list:
  - `ERP_API_ENABLED=true`
  - `ERP_API_BASE_URL` points to a reachable HRM host
  - the user has an active bridged HRM session (log out and log in again if
    needed)

### HRM read path vs local registry write path

| Layer | Source | Purpose |
|-------|--------|---------|
| HRM read | `hrm` via `ErpApiClient` + bridged session token | Sectors, employees, managed-sector lookups |
| Local write | `new_attendance_devices` in app DB | Device approval workflow (`status`, `sector_id`) |

iClock device pings may refresh device metadata locally, but they must not
downgrade an already approved or rejected device back to pending.

## ZKTeco SenseFace 3A

- Device protocol: `/iclock/*` via `App\Http\Controllers\ZKTeco\AdmsController`
- Dashboard API: `/api/zkteco/*` (JWT + permissions)
- Livewire UI: `/zkteco/dashboard`, `/zkteco/register-user`
- Register User: sector → approved device → typable employee combobox (2+ chars,
  client-side filter when HRM omits search); PIN from the `emp_id` suffix;
  **Register new user** path with optional name/PIN (default next global PIN)
- Attendance Requests grid: sector name (session HRM sectors), designation, and
  department from HRM employee data; Requested Time shows `HH:mm / HH:mm` or
  `HH:mm / no out time yet` when out is missing. `querydata` dumps do not create
  a new attendance day and do not set or move In. Day-shifted punches
  (`payload.device_time_raw`) are audit-only for attendance. Dump-only /
  only-shifted days are discarded by repair. `zkteco:repair-after-deploy-sha`
  heals dump-pulled Ins when `.zkteco-backend-sha` changes. Live merge and
  repair do not treat a dump clone as out on a day that already has live `rtlog`
  unless that dump punch is an exit.
- **Queue Sync** (dashboard): force-refresh read-only user queries
  (`tablename=user` + optional `USERINFO`); ingests `querydata`,
  `cdata tabledata/user`, and `cdata USERINFO`; soft-deletes users missing from
  the device on reconcile (shown as **Deleted** in UI); never deletes users on
  the physical device
- Retention: dashboard **Database Storage** on `/zkteco/dashboard`
  (always-visible prune bar). Open **`/zkteco-pc.php`** once as Super Admin (not
  `/zkteco-prune-console.php`); **Confirm & Run CLI prune** on that page and
  stay until done or the abort line appears, then hard-refresh the dashboard.
  Attendance repair always runs before deletes or leftover body purge. Daily
  prune backfills leftover payloads, then nulls remaining `raw_body` and runs
  `VACUUM ANALYZE`. Allocated PostgreSQL size drops only after Super Admin
  **`/zkteco-vr.php`** (`zkteco:reclaim-raw-log-disk`, `VACUUM FULL`) when
  devices are quiet — stay until done. A brief 502 is possible only if the
  exclusive lock is held. Do not use `/zkteco-vd.php`. Do not overlap reclaim
  with a running prune. Scheduled cleanup/prune abort if repair fails.

See `docs/ZKTECO_ACCESS_CONTROL.md` for protocol details (including
direction-aware in/out pairing, min gap, and future clock clamp). Data lifecycle
and storage management: `docs/DATA_LIFECYCLE.md`.

## HRM parity coverage

- Machines & Attendance: requests, supervisors, devices, registered faces
- Reports: attendance punches, Android analytics, geo trails, Farm & Dealer
  field activity, plus Markets / Dealers / Farms list + visit trail pages
  (`docs/REPORTS.md`)
- User & Admin: users, roles, permissions, user activity, log activity
- Settings: SMS only (sectors/shifts/HR via the HRM API)
- ZKTeco: dashboard, register user, iClock ingestion

## Tests

```bash
php artisan test
```

Covers ACL, the HRM client (mocked HTTP), iClock smoke, ZKTeco registration, the
dashboard API, print formats and the public integration surface.

## Notes

- ZKTeco device traffic is accepted through `/iclock/*` (CSRF-exempt).
- Hikvision PushSDK traffic arrives on `/iot/*` and `/hikvision/*` (CSRF-exempt).
- `/dashboard` redirects to `/zkteco/dashboard` (Overview → ZKTeco ADMS entry).
- This repository intentionally excludes legacy HRM modules outside the target
  scope.
