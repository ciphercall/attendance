# PCNS Notifications (Attendance, generalized demo instance)

This app runs its **own isolated PCNS Hub instance** (no sharing with other projects). This document
covers the project-side integration; the hub itself is the standalone `pcns` repository
(`docs/INTEGRATION_GUIDE.md`, `docs/ARCHITECTURE.md`).

- Generalized instance: app code `attendance_demo`, hub port **8014**, Reverb port **8094**, database
  `pcns_attendance_demo`. (The office copy of this app uses `attendance` + `pcns_attendance`.)
- Event keys and route keys are prefixed with `config('pcns.app')` at runtime
  (`attendance_demo.device.offline`, `attendance_demo.device.view`); **permissions are never prefixed**
  (`device.offline.notify`, `employee.absent.notify`, `notification.manage`).
- Single-company app: `config('pcns.company_ref')` (default `1`) is the only company reference; the
  rule editor locks the company selector to it and the inbox refuses any other `company` filter.

## Backend files

| File | Purpose |
|---|---|
| `config/pcns.php` | `enabled`, `sandbox`, `app`, `company_ref`, `url`, `key`, `secret`, `reverb_url`, `reverb_key`, `origin`, `allow_http` + detector windows (`offline.grace_minutes`, `absent.cutoff`, `absent.skip_weekend`, `absent.max_per_scan`) |
| `app/Pcns/Client.php` | HMAC-signed hub calls, short-lived user tokens (`inbox`/`socket`), inbox/socket proxy, schema/catalog sync |
| `app/Pcns/Events.php` | Event catalog (2 events), record loaders, route registry, placeholders, conditions, both detectors (`scan()`), reminder candidates, default rules |
| `app/Pcns/Access.php` | Active-user/permission checks (Spatie + `is_super_admin`/`is_admin` flags), sector scope (`user_manages_sectors`), record `canView`, recipient resolution, catalog/lookup data |
| `app/Pcns/Outbox.php` | Transactional outbox (`emit`), template rendering, leased dispatch with retry/quarantine/pause |
| `app/Pcns/Controller.php` | `/pcns/*`: context, socket-token, socket-authorize, inbox proxy (list/unread-count/read/read-all/resolve), rules CRUD + preview |
| `routes/pcns.php` | Mounted inside the `auth` (web session) group in `routes/web.php` under prefix `pcns` |
| `routes/console.php` | `pcns:dispatch`, `pcns:reminders`, `pcns:scan`, `pcns:sync-registry`, `pcns:sync-catalog`, `pcns:bootstrap`, `pcns:demo-seed` + the four schedule entries |
| `database/migrations/2026_12_21_120000_create_pcns_tables.php` | `pcns_*` tables (jsonb on PostgreSQL), the three Spatie permissions for both guards (no role grants), the two default rules (disabled, bn + en) |
| `app/Livewire/Pcns/InboxPage.php` + `resources/views/livewire/pcns/inbox-page.blade.php` | `/notifications` |
| `app/Livewire/Pcns/RulesPage.php` + `resources/views/livewire/pcns/rules-page.blade.php` | `/notifications/rules` (guarded by `notification.manage`) |
| `app/Livewire/MachinesAttendance/AttendanceDeviceDetailPage.php` | `/machines-attendance/attendance-devices/{device}` — read-only deep-link target |
| `app/Livewire/MachinesAttendance/EmployeeAttendanceDetailPage.php` | `/machines-attendance/employee-attendance/{employee}` — read-only deep-link target |
| `resources/views/components/layout/pcns-bell.blade.php` + `resources/js/pcns.js` | Topbar bell (Alpine), included from `components/layout/topbar.blade.php` |
| `tests/Feature/PcnsTest.php` | Outbox/dedupe/reminders, detectors, rules, retry signatures, inbox identity, sync, sandbox/disabled, Livewire pages, bell |

## Environment

```dotenv
PCNS_ENABLED=false                 # true to emit/dispatch and proxy the inbox live
PCNS_SANDBOX=true                  # true writes outbox rows as status=sandbox and never calls the hub
PCNS_APP_CODE=attendance_demo      # instance app code
PCNS_COMPANY_REF=1                 # the single company reference for this installation
PCNS_URL=http://127.0.0.1:8014     # isolated attendance hub
PCNS_KEY_ID=<uuid>
PCNS_SECRET=<64 hex>
PCNS_FRONTEND_ORIGIN=http://127.0.0.1:8111
PCNS_REVERB_URL=                   # ws://127.0.0.1:8094 or wss://pcns-attendance-demo.ciphercall.dev
PCNS_REVERB_KEY=                   # hub REVERB_APP_KEY (public)
PCNS_ALLOW_HTTP=false              # true only for private network http URLs
PCNS_OFFLINE_GRACE_MINUTES=15      # device-offline grace window
PCNS_ABSENT_CUTOFF=18:00           # absent sweep runs only after this local time
PCNS_ABSENT_SKIP_WEEKEND=true      # skip Fri/Sat (the app's weekend definition)
```

Frontend build flag: `VITE_PCNS_ENABLED` is optional. Unset means "follow `PCNS_ENABLED`";
`false` forces the static **Demo** list with no inbox calls; `true` forces live mode.

## Event catalog

| Event key | Detector (`pcns:scan`) | Data source | Link route | Permission |
|---|---|---|---|---|
| `{app}.device.offline` | approved ZKTeco/Hikvision terminal that stopped checking in | ZKTeco: `ZktecoDevicePresence::isOnline()` (newest `zkteco_raw_logs` row inside `devices.presence.zkteco_online_minutes`, default 2 min). Hikvision: `hikvision_devices.last_seen_at` vs `devices.presence.hikvision_online_minutes` (default 10 min). Only `new_attendance_devices.status = approved`, soft-deleted excluded, device silent ≥ `pcns.offline.grace_minutes` | `/machines-attendance/attendance-devices/{id}` (`{app}.device.view`) | `device.offline.notify` |
| `{app}.employee.absent` | approved employee with no attendance day for today | roster `erp_employees.employment_status = approved`; presence `new_attendance_requests` (`request_date` = today, `LOWER(status) <> 'rejected'`) | `/machines-attendance/employee-attendance/{id}` (`{app}.employee.view`) | `employee.absent.notify` |

Both events are **detector-driven**: nothing in the app emitted a notification before, so `pcns:scan`
walks the two real data sources instead of hooking a write path. Both are registered with
`record_type` `device` / `employee`, `schema_version` 1 and `mandatory = false`.

### Dedupe windows

- Device offline: `dedupe_suffix = offline:{last_seen at minute precision}`. One notification per
  offline episode; a terminal that comes back (newer `last_seen`) and drops again starts a new
  episode. A terminal that was **never seen** uses `offline:never:{date}` (at most one a day).
- Employee absent: `dedupe_suffix = absent:{date}` per employee per rule.

### Detector safety rails

- The absent sweep only runs after `pcns.absent.cutoff` and (by default) not on Friday/Saturday —
  the same weekend rule `TeamAttendanceDetailsAggregator` uses.
- When there is **no attendance day at all** for the date, the sweep stands down and logs
  `pcns.absent.skipped` instead of flagging the whole roster (the punch feed is almost certainly
  down). `pcns.absent.max_per_scan` (default 500) bounds one run.
- The offline detector only considers **approved** terminals and waits out `pcns.offline.grace_minutes`
  so a freshly approved terminal cannot alert before its first poll.

### Recipients and record access

- `Access::allows()`: `is_super_admin` bypasses everything; `is_admin` bypasses everything **except**
  `notification.manage`; otherwise Spatie `hasPermissionTo()` (unknown permission → denied).
- `approver` recipients = super admins + `is_admin` users + users holding the event's
  `approver_permission` (`device.offline.notify` / `employee.absent.notify`) through a role or
  directly.
- `Access::canView()` mirrors the page guards: `attendance.devices.view` for devices,
  `attendance.employee_details.view` for employees, plus the sector scope
  (`user_manages_sectors`; privileged users bypass it, a record without a sector is privileged-only).
  Deep links are re-checked on every click, so a revoked permission or sector returns 403.
- Rules `sector_id` narrows recipients to users managing that sector.
- `requester` is accepted by validation but resolves to nobody for these records (no creator user);
  the editor only offers `role`, `user`, `approver`.

### Default rules

Seeded **disabled** with bn + en templates and an `approver` recipient:

- device offline — priority `critical`, condition field `min_offline_minutes` (0 = no threshold),
  reminders allowed.
- employee absent — priority `normal`, reminders allowed.

`escalate_event` is not configured for either event, so `escalate_minutes` must stay 0 (the API
rejects it otherwise). Editing an existing `critical` rule is limited to super admins (same rule as
the canonical Transport integration).

## Permissions

| Permission | Meaning |
|---|---|
| `notification.manage` | Edit rules (`/notifications/rules`, `/pcns/rules*`). Super admin or an explicit Spatie grant — `is_admin` alone is **not** enough |
| `device.offline.notify` | Approver grant for the device-offline event |
| `employee.absent.notify` | Approver grant for the employee-absent event |

Seeded by the migration for both `web` and `api` guards with **no role grants**, and added to
`config/permissions.php` so the ACL screens can list them. `PermissionSeeder` (unchanged) grants
every catalog permission to the existing Super Admin role on the next seed, which is this app's
normal ACL behaviour.

## Endpoints

All under the `auth` (web session) group, prefix `/pcns`, JSON responses (errors render JSON because
`pcns/*` is in `shouldRenderJsonWhen`). POST/PATCH are CSRF protected — the browser sends
`X-CSRF-TOKEN` and `Accept: application/json`.

| Method | Path | Purpose |
|---|---|---|
| GET | `/pcns/context` | enabled, sandbox, app, companies, manage, socket, event metadata |
| GET | `/pcns/socket-token` | short-lived socket token + Reverb url/key/channel |
| POST | `/pcns/socket-authorize` | private channel authorization |
| GET | `/pcns/inbox` | inbox list (limit/priority/unread/cursor) |
| GET | `/pcns/inbox/unread-count` | unread total |
| PATCH | `/pcns/inbox/{id}/read` | mark one read |
| POST | `/pcns/inbox/read-all` | mark all read |
| GET | `/pcns/inbox/resolve` | record check + hub path resolution → `{path}` |
| GET | `/pcns/rules` | rules, roles/users/sectors, audit, outbox counts, paused, event metadata |
| POST | `/pcns/rules` | create a rule |
| PATCH | `/pcns/rules/{id}` | update a rule (optimistic `version`, 409 on conflict) |
| POST | `/pcns/rules/{id}/preview` | render message + recipients + condition match for a record |

Pages: `/notifications` (`pcns.notifications`, every authenticated user) and `/notifications/rules`
(`pcns.notifications.rules`, guarded inside the component by `notification.manage`).

## Commands and schedule

| Command | Purpose |
|---|---|
| `pcns:dispatch {--limit=100} {--resume} {--force}` | send queued outbox rows; `--resume` clears the pause flag |
| `pcns:reminders` | re-notify still-open device/absent conditions per each rule's `reminder_minutes` |
| `pcns:scan` | run both detectors |
| `pcns:sync-registry` | register routes + event types (`PUT /applications/{app}/schema`) |
| `pcns:sync-catalog` | upsert users + the single company (`PUT /applications/{app}/catalog`) |
| `pcns:bootstrap {--demo}` | registry + catalog sync (deploy-time) |
| `pcns:demo-seed` | enable the device rule and queue one sample device-offline event |

Schedule (in `routes/console.php`, registered only while `PCNS_ENABLED=true`; the existing ~14
schedules are untouched):

- `pcns:dispatch` — every 5 seconds
- `pcns:reminders` — every minute
- `pcns:scan` — every 5 minutes (device presence each run, the absent sweep only after the cutoff)
- `pcns:sync-catalog` — hourly

## UI

- **Bell** (`components/layout/pcns-bell.blade.php`, in the topbar next to search/theme/user):
  Alpine component from `resources/js/pcns.js` (`window.pcnsBell`). Loads `/pcns/context`, inbox
  (latest 5) + unread count; polls every 30 s while visible, pauses while hidden and refreshes on
  `visibilitychange`/`online`; optional WebSocket via `/pcns/socket-token` (Pusher protocol,
  backoff 1.5 s → 60 s, `inbox.changed` triggers a refresh). Click an item → mark read → resolve →
  navigate (path must start with `/` and not `//`), toast on 403/error. When `PCNS_ENABLED=false`
  (or a `VITE_PCNS_ENABLED=false` build) the server-rendered **Demo** list shows and no inbox call
  is made.
- **Inbox** (`/notifications`): All/Unread tabs, priority select, refresh, mark-all-read, per-row
  mark-read, cursor pagination (Previous/Next), deep-link click. Uses `App\Pcns\Controller`
  in-process (same validation/identity as the JSON endpoints).
- **Rules** (`/notifications/rules`, `notification.manage`): event selector, priority, company
  (locked), sector, condition fields, recipients (role/user/approver) with role & user pickers,
  cooldown/reminder/escalate, bn + en title/body with the allowlisted placeholders, preview by
  record id, outbox counts, audit trail, paused indicator.
- **Deep-link pages**: read-only device page (`/machines-attendance/attendance-devices/{id}`) and
  employee attendance page (`/machines-attendance/employee-attendance/{id}`). The hub's route registry
  requires `{id}` in `url_pattern` and none of the existing pages had one, so these two minimal
  pages were added rather than linking to a list page that cannot carry an id.
- Navigation: a `Notifications → Inbox` entry in `config/navigation.php`, visible to every
  authenticated user through the new `auth_only` flag in `NavigationService::isVisible()`
  (permission-gated entries are unchanged). The rules link sits inside the inbox header for users
  who have `notification.manage`.

## Verification

```bash
# 1. Start the isolated attendance hub (pcns repo) on port 8014, database pcns_attendance_demo,
#    PCNS_APP_CODE=attendance_demo, matching PCNS_KEY_ID / PCNS_SECRET, Reverb on 8094.
# 2. In this app: PCNS_ENABLED=true, PCNS_SANDBOX=false, PCNS_URL=http://127.0.0.1:8014,
#    PCNS_REVERB_URL=ws://127.0.0.1:8094, PCNS_REVERB_KEY=<hub REVERB_APP_KEY>.
php artisan migrate
php artisan pcns:bootstrap          # registry + catalog
php artisan pcns:demo-seed          # optional sample notification
php artisan schedule:work
npx vite build                      # frontend assets
php artisan test --filter=PcnsTest  # SQLite in-memory, HTTP faked
```

Test coverage (`tests/Feature/PcnsTest.php`): prefixed catalog + disabled default rules + un-granted
permissions; device-offline episode dedupe + reminder window + reappearance; Hikvision presence and
the absent sweep (incl. the "feed down" stand-down); transaction rollback, dedupe, sandbox and
disabled modes; retry byte-identical payload + HMAC signature + idempotency key; inbox proxy
identity/company isolation/404 passthrough; rule preview, optimistic version 409, `notification.manage`
vs `is_admin`, audit row; deep-link resolve sector checks and route-key validation; registry/catalog
sync payloads and sandbox skip; Livewire inbox + rules pages (data, permission guard, save with
version, placeholder rejection); demo bell markup; read-only deep-link pages; command registration.

Manual smoke test: enable a rule, break a terminal's `/iclock` contact (or insert an employee without
an attendance day after the cutoff), run `php artisan pcns:scan` then `php artisan pcns:dispatch`,
and confirm the bell badge, the inbox page, mark-read, and the deep link to the device/employee page.
