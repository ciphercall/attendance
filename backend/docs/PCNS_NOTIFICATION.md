# PCNS Notifications (Attendance, generalized instance)

Notifications are **embedded in this app**. A rule match writes a row to
`pcns_events` and, unless sandboxed, one row per resolved recipient to
`pcns_notifications` — both in this project's own database, inside the business
transaction. The `/pcns/*` endpoints read those tables directly: there is no
external hub, no HTTP client and no outbox/dispatch hop. Realtime push is an
optional **same-origin Reverb** channel; without it the bell and inbox poll.

- Instance app code: `config('pcns.app')` (default `attendance_demo`). Event keys and route keys are
  prefixed with it at runtime (`attendance_demo.device.offline`, `attendance_demo.device.view`);
  **permissions are never prefixed** (`device.offline.notify`, `employee.absent.notify`,
  `notification.manage`).
- Single-company app: `config('pcns.company_ref')` (default `1`) is the only company reference; the
  rule editor locks the company selector to it and the inbox refuses any other `company` filter.

## Backend files

| File | Purpose |
|---|---|
| `config/pcns.php` | `enabled`, `sandbox`, `app`, `company_ref`, `origin`, `reverb_url`, `reverb_internal_url` + detector windows (`offline.grace_minutes`, `absent.cutoff`, `absent.skip_weekend`, `absent.max_per_scan`) |
| `config/reverb.php` | Reverb server + app credentials (`REVERB_APP_ID`/`KEY`/`SECRET`). Optional: when unset the realtime socket stays off and the UI polls |
| `app/Pcns/Events.php` | Event catalog (2 events), record loaders, route registry, placeholders, conditions, both detectors (`scan()`), reminder candidates, default rules |
| `app/Pcns/Access.php` | Active-user/permission checks (Spatie + `is_super_admin`/`is_admin` flags), sector scope (`user_manages_sectors`), record `canView`, recipient resolution, lookup data |
| `app/Pcns/Outbox.php` | Local materialisation: `emit()` (must run inside the business transaction) writes one `pcns_events` row per rule match plus one `pcns_notifications` row per recipient (chunked 500), dedupe/cooldown/reminders/escalation, template rendering, best-effort `inbox.changed` signal after commit |
| `app/Pcns/Realtime.php` | Optional Reverb channel: short-lived socket token (mint/verify), private-channel authorization, `inbox.changed` publish (2 s timeout, never throws) |
| `app/Pcns/Controller.php` | `/pcns/*`: context, socket-token, socket-authorize, local inbox (list/unread-count/read/read-all/resolve), rules CRUD + preview |
| `routes/pcns.php` | Mounted inside the `auth` (web session) group in `routes/web.php` under prefix `pcns` |
| `routes/console.php` | `pcns:reminders`, `pcns:scan`, `pcns:demo-seed` + the two schedule entries |
| `database/migrations/2026_12_21_120000_create_pcns_tables.php` | `pcns_rules`, `pcns_rule_recipients`, `pcns_rule_messages`, `pcns_rule_audit`, `pcns_dedupe` (left untouched by the embedded migration), the three Spatie permissions for both guards (no role grants), the two default rules (disabled, bn + en) |
| `database/migrations/2026_12_28_000001_create_pcns_embedded_tables.php` | `pcns_notifications` + `pcns_events` (jsonb on PostgreSQL, indexes for the inbox/read-state/pagination queries) |
| `app/Livewire/Pcns/InboxPage.php` + `resources/views/livewire/pcns/inbox-page.blade.php` | `/notifications` |
| `app/Livewire/Pcns/RulesPage.php` + `resources/views/livewire/pcns/rules-page.blade.php` | `/notifications/rules` (guarded by `notification.manage`) |
| `app/Livewire/MachinesAttendance/AttendanceDeviceDetailPage.php` | `/machines-attendance/attendance-devices/{device}` — read-only deep-link target |
| `app/Livewire/MachinesAttendance/EmployeeAttendanceDetailPage.php` | `/machines-attendance/employee-attendance/{employee}` — read-only deep-link target |
| `resources/views/components/layout/pcns-bell.blade.php` + `resources/js/pcns.js` | Topbar bell (Alpine), included from `components/layout/topbar.blade.php` |
| `tests/Feature/PcnsTest.php` | Emit/dedupe/reminders, detectors, inbox + isolation, resolve, rules, context/socket, Livewire pages, bell, demo seed |

## Environment

```dotenv
PCNS_ENABLED=false                 # true to emit and serve the inbox live
PCNS_SANDBOX=true                  # true writes only a pcns_events row (status=sandbox)
PCNS_APP_CODE=attendance_demo      # instance app code (prefixes event/route keys)
PCNS_COMPANY_REF=1                 # the single company reference for this installation
PCNS_FRONTEND_ORIGIN=http://127.0.0.1:8111
PCNS_REVERB_URL=                   # browser ws(s) URL, e.g. ws://127.0.0.1:8080; unset derives it from the request host
PCNS_REVERB_INTERNAL_URL=http://127.0.0.1:8080   # server -> Reverb publish endpoint
REVERB_APP_ID=                     # all three required to turn the realtime socket on
REVERB_APP_KEY=
REVERB_APP_SECRET=
REVERB_HOST=
REVERB_PORT=443
REVERB_SCHEME=https
REVERB_SERVER_HOST=0.0.0.0
REVERB_SERVER_PORT=8080
PCNS_OFFLINE_GRACE_MINUTES=15      # device-offline grace window
PCNS_ABSENT_CUTOFF=18:00           # absent sweep runs only after this local time
PCNS_ABSENT_SKIP_WEEKEND=true      # skip Fri/Sat (the app's weekend definition)
```

Realtime is opt-in: the socket (and `context.socket`) is enabled only when
`PCNS_ENABLED=true` **and** `REVERB_APP_ID`, `REVERB_APP_KEY` and `REVERB_APP_SECRET` are all set.
Otherwise the bell and inbox poll `/pcns/inbox`.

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

### What a rule match writes

- one `pcns_events` row: `event_key`, `schema_version`, `record_type`, `record_id`, `company_ref`,
  `actor_ref` (the authenticated user when there is one), `recipient_count`, `status`
  (`delivered`, or `sandbox` when `PCNS_SANDBOX=true` — no inbox rows in that case), `occurred_at`.
- unless sandboxed, one `pcns_notifications` row per resolved recipient (`user_id`, `event_key`,
  `schema_version`, `record_type`, `record_id`, `company_ref`, `title` / `body` as JSON maps of every
  rule locale, `priority`, `mandatory`, `actor_ref`, `read_at = null`), inserted in chunks of 500.
- after commit, when Reverb is enabled, one best-effort `inbox.changed` signal per recipient.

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
`pcns/*` is in `shouldRenderJsonWhen`). The session is the identity — no token identifies the user,
and every inbox query is scoped to `user_id = auth()->id()` and the caller's company refs.
POST/PATCH are CSRF protected — the browser sends `X-CSRF-TOKEN` and `Accept: application/json`.

| Method | Path | Purpose |
|---|---|---|
| GET | `/pcns/context` | enabled, sandbox, app, companies, manage, socket, event metadata |
| GET | `/pcns/socket-token` | socket credentials when Reverb is configured (`socket:false`, `token/url/key: null` otherwise) |
| POST | `/pcns/socket-authorize` | private channel authorization (`{auth: "{key}:{hmac}"}`), 403 without Reverb or a valid user token |
| GET | `/pcns/inbox` | inbox list from `pcns_notifications` (`limit`, `priority`, `unread`, `company`, `after_id`, `cursor`) |
| GET | `/pcns/inbox/unread-count` | unread total for the caller |
| PATCH | `/pcns/inbox/{id}/read` | mark one notification read (idempotent; 404 when the row is not the caller's) |
| POST | `/pcns/inbox/read-all` | mark every unread row of the caller read → `{data: {updated, through_id}}` |
| GET | `/pcns/inbox/resolve` | re-check the record (`Events::routeRecord` + `Access::canView`) → `{path}` from `Events::routes()` |
| GET | `/pcns/rules` | rules, roles/users/sectors, audit, `outbox: []`, `paused: false`, event metadata |
| POST | `/pcns/rules` | create a rule |
| PATCH | `/pcns/rules/{id}` | update a rule (optimistic `version`, 409 on conflict) |
| POST | `/pcns/rules/{id}/preview` | render message + recipients + condition match for a record |

Pages: `/notifications` (`pcns.notifications`, every authenticated user) and `/notifications/rules`
(`pcns.notifications.rules`, guarded inside the component by `notification.manage`).

## Realtime (optional same-origin Reverb)

The browser never talks to a second service. When Reverb is configured:

1. `GET /pcns/context` reports `socket: true`.
2. `GET /pcns/socket-token` returns `{user_id, token, channel: "private-user.{id}", url, key,
   socket: true}` with `Cache-Control: no-store`. `url` is `PCNS_REVERB_URL` when set, otherwise
   `ws(s)://<current request host>`; `token` is a 300 s HMAC token bound to the user id.
3. The browser opens `ws(s)://…/app/{key}?protocol=7&client=pcns`. The `/app/` path is the **same
   origin** — the web server proxies it to this project's own Reverb process (`php artisan
   reverb:start`).
4. On `pusher:connection_established` the frontend posts `{socket_id, token}` to
   `/pcns/socket-authorize`; the server verifies the token (`Realtime::verifyToken`) and answers
   `{auth: "{key}:{hmac_sha256(socket_id:channel)}"}` for `private-user.{id}`.
5. After a committing `emit()`, `Realtime::notify()` POSTs `inbox.changed` to
   `{PCNS_REVERB_INTERNAL_URL}/apps/{app_id}/events` for each recipient channel. It has a 2 s timeout
   and swallows every failure (logged as `PCNS realtime signal failed`) — a dead Reverb never breaks a
   business write.

Without `REVERB_APP_ID`/`KEY`/`SECRET` nothing above runs: `socket` is `false`, the token endpoint
returns nulls and `authorizeSocket` answers 403. The bell then polls `/pcns/inbox` every 30 s
(exponential backoff on failures, paused while the tab is hidden) and refreshes on
`visibilitychange`/`online` — the WebSocket, when present, is only a "refresh now" hint.

## Commands and schedule

| Command | Purpose |
|---|---|
| `pcns:reminders` | re-notify still-open device/absent conditions per each rule's `reminder_minutes` |
| `pcns:scan` | run both detectors |
| `pcns:demo-seed` | enable the device rule and emit one sample device-offline notification into the local inbox |

There is no dispatcher, registry or catalog sync, and no deploy-time bootstrap: notifications never
leave the database, so nothing has to be registered elsewhere.

Schedule (in `routes/console.php`, registered only while `PCNS_ENABLED=true`; the existing ~14
schedules are untouched):

- `pcns:reminders` — every minute
- `pcns:scan` — every 5 minutes (device presence each run, the absent sweep only after the cutoff)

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
  in-process (same validation/identity/rows as the JSON endpoints).
- **Rules** (`/notifications/rules`, `notification.manage`): event selector, priority, company
  (locked), sector, condition fields, recipients (role/user/approver) with role & user pickers,
  cooldown/reminder/escalate, bn + en title/body with the allowlisted placeholders, preview by
  record id, audit trail. The outbox card stays empty and the paused badge never shows (nothing is
  queued or dispatched anymore).
- **Deep-link pages**: read-only device page (`/machines-attendance/attendance-devices/{id}`) and
  employee attendance page (`/machines-attendance/employee-attendance/{id}`). The PCNS route registry
  (`Events::routes()`) requires `{id}` in `url_pattern` and none of the existing pages had one, so
  these two minimal pages were added rather than linking to a list page that cannot carry an id.
- Navigation: a `Notifications → Inbox` entry in `config/navigation.php`, visible to every
  authenticated user through the `auth_only` flag in `NavigationService::isVisible()`
  (permission-gated entries are unchanged). The rules link sits inside the inbox header for users
  who have `notification.manage`.

## Verification

```bash
php artisan migrate                  # applies 2026_12_21 (rules/permissions) and 2026_12_28 (embedded tables)
php artisan pcns:demo-seed           # optional: one sample device-offline notification in the local inbox
php artisan reverb:start             # optional realtime: REVERB_APP_ID/KEY/SECRET set, PCNS_REVERB_URL=ws://127.0.0.1:8080
php artisan schedule:work            # pcns:reminders every minute, pcns:scan every 5 minutes
php artisan test --filter=PcnsTest   # SQLite in-memory; no HTTP is sent
```

Test coverage (`tests/Feature/PcnsTest.php`): prefixed catalog + disabled default rules + un-granted
permissions; emit requires a business transaction, rollback removes rows, one `pcns_notifications`
row per resolved recipient plus one `pcns_events` row, duplicate dedupe; sandbox (`status=sandbox`,
no inbox rows) and disabled modes; device-offline episode dedupe + reminder window + reappearance;
Hikvision presence and the absent sweep (incl. the "feed down" stand-down); inbox list shape,
priority/unread/company filters, `user_id` rejection, unread count, idempotent read, read-all
`through_id`, 404 on unknown id, cursor pagination and per-user isolation; deep-link resolve
(route registry path, 422 on bad route/non-numeric id, 403 outside the sector); rule preview,
optimistic version 409, `notification.manage` vs `is_admin`, critical-rule super-admin guard, audit
row; context/socket-token/socket-authorize without Reverb (socket off) and with Reverb configured
(token, url/key/channel, HMAC auth, tampered/other-user token 403); Livewire inbox + rules pages
against local rows; demo bell markup; read-only deep-link pages; demo seed and command registration.

Manual smoke test: enable the device rule, break a terminal's `/iclock` contact (or insert an
employee without an attendance day after the cutoff), run `php artisan pcns:scan`, then confirm the
bell badge, the inbox page, mark-read, and the deep link to the device/employee page.
