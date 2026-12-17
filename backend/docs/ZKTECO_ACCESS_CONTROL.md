# ZKTeco Access Control Integration

Last updated: August 22, 2026

Canonical protocol reference: `hrm/docs/ZKTECO_ACCESS_CONTROL.md`. This document describes the same SenseFace 3A stack as implemented in **attendance-automation**.

> **Multi-vendor note.** ZKTeco remains on `/iclock/*` with the flow below. Hikvision DS-K1T343 terminals run alongside it on the separate `/iot/*` PushSDK/OTAP ingress and write `hikvision_*` tables; both feed the same `new_attendance_requests` workflow. See [`HIKVISION_PUSH_SDK.md`](HIKVISION_PUSH_SDK.md) and [`DEVICE_USER_SYNC.md`](DEVICE_USER_SYNC.md). No ZKTeco table or command template changes for the Hikvision integration.

## Diagnosing delivery from the app, not from a shell

`/admin/diagnostics` (permission `admin.diagnostics.view`) answers "why is attendance not arriving"
without shell access, which matters because production is a Plesk subscription and the operator cannot
SSH in during an incident. It reads only application-owned data and never modifies a device.

The panels are ordered by the cause each one rules out:

1. **Delivery** — per endpoint, how many requests arrived and when, plus the most recent uploads with
   their byte count and whether they produced rows (`processed_at`). A raw upload with a body and a null
   `processed_at` means *arrived and produced nothing* — the signal that used to be invisible.
   A warning appears when **only** `/iclock/getrequest` is arriving: the terminal is polling but not
   uploading.
2. **Ingestion** — access events, attendance requests, the count of punches stamped *ahead of the server
   clock* (silently discarded by `isUnusableMachinePunchTime()`), and PINs that match no
   `erp_employees` row.
3. **Application log** — a bounded tail (last 512 KB, `fseek`, never `file()`) with level and keyword
   filters and credential values masked.

Three log keys make the silent paths searchable, and the page names them:

| Key | Meaning |
|---|---|
| `zkteco.rtlog_parsed_zero` | A non-empty upload produced zero events. Records body size, line count, the field names the parser saw and a masked first line. |
| `zkteco.attendance_skip` | A stored event did not become attendance, with `reason`: `no-pin-time`, `not-access-category`, `day-shifted`, `clock-skew`. |
| `zkteco.device_registration_failed` | Device registration, which runs as a side effect of logging, failed. |

**Response recording.** `zkteco_raw_logs` gained `response_status` and `response_preview`, written by
`LogAdmsResponse` middleware on the whole `/iclock` group. Before that the table recorded the request and
never our answer, so a 500 and a 200 were indistinguishable in the only table that captures delivery. The
preview is masked at write time. Until `php artisan migrate --force` runs, the page says so rather than
failing.

**`record()` must never fail a request.** It runs on every iclock request, before any handler, and
registration is a side effect of it. An exception there used to 500 the request *before* ingestion — and a
5xx is the one response that guarantees the terminal retries the same body forever. Registration is now
guarded and logged.

## Architecture

Hybrid ADMS / iClock — the device polls the backend; the backend never connects to the device directly.

```
Device → /iclock/* (AdmsController)
       → zkteco_raw_logs (audit)
       → ZktecoAnalyticsIngestionService → zkteco_access_events / zkteco_device_statuses
       → AttendanceRequestWorkflowService → new_attendance_requests (zkteco_daily_span)
       → DeviceCommandQueue → zkteco_device_commands (registration / query / delete)
```

### Dual-device same day (machine + Android)

`AttendanceRequestWorkflowService` keeps **one** `new_attendance_requests` row per employee/date:

- Machine events (`mergeDailySpanRequest`) use **last-punch-wins** for live `rtlog` / `tabledata`:
  - Earliest punch of the civil day → **in** (exit-only punches never invent in, and never insert an empty row).
  - After in exists, **every later live punch updates out**; the final out is the last punch of the day.
  - **`querydata` dumps** do **not** insert a new attendance day. They do **not** set or move **in**. They do **not** extend out unless the punch is an exit (`in_out_status === 1`) on a day that already has a row. Live `rtlog` still creates the day and last-punch-wins out.
  - **Day-shifted punches** (ingest receive-time clamp with `payload.device_time_raw` when civil day ≠ original device day) are **audit-only**: stored in `zkteco_access_events` but never create a day, set In, or extend Out. That stops phantom Ins (e.g. dump/clone **10:18** while the person was not at the device) when HH:MM was kept on today’s civil day.
  - **Dump-only / only-shifted days** (no usable unshifted live `rtlog` / empty-legacy source that civil day) are **not attendance**. Repair discards them (`[discard-dump-replay]`): pending `zkteco` / `zkteco_daily_span` leftovers are deleted; mixed / approved / android rows keep the record with in/out cleared. Unique dump clocks (08:42 / 18:56) and skip-day clones (yesterday empty) are discarded the same way. A live `rtlog` that day keeps the row; dump still cannot set In or set out unless exit.
  - Optional debounce: `zkteco.attendance_out_min_gap_minutes` (default **0**). Mid-day re-verifies may briefly show as out until a later punch overwrites them.
- Android self-punch (`submitOrUpdate`) finds the same-day row (including `zkteco_daily_span`) and sets in or out without creating a second row; `device_type` may become `mixed`. Client out ahead of server `now()` beyond grace is ignored / cleared.
- Device punch **HH:MM is preserved**; only civil day may shift when the device day is ahead of receive (see ingest guard below). Mixed dumps (some punches on or before receive day) shift **only** the ahead days. Fully-ahead dumps still use a packet-wide batch delta. Ops: enable NTP on SenseFace and confirm LCD date after ADMS `TimeZone`/`SyncTime` init.

Web Attendance Requests and the mobile list API both read this table (no android-only filter).

## Key services

| Service | Path |
|---------|------|
| iClock handler | `app/Http/Controllers/ZKTeco/AdmsController.php` |
| Analytics ingestion | `app/Services/ZKTeco/ZktecoAnalyticsIngestionService.php` |
| Command queue | `app/Services/ZKTeco/DeviceCommandQueue.php` |
| Device registry | `app/Services/AttendanceDeviceRegistryService.php` |
| Attendance workflow | `app/Services/AttendanceRequestWorkflowService.php` |
| ERP sectors/employees | `app/Services/Erp/ErpApiClient.php` |

## Routes

### Device-facing (public, no Laravel session cookies)

Registered in [`routes/iclock.php`](../routes/iclock.php) with the `api` middleware stack (not the web session stack). SenseFace 3.3.x Security PUSH firmware sends `Accept: application/push` and `Cookie: token=...`; responses use `application/push;charset=UTF-8` when the device requests it (otherwise `text/plain`). Init, registry, push, and tabledata ACKs set `Set-Cookie: token={RegistryCode}; Path=/iclock` via `ZktecoDeviceSession` — not `PHPSESSID`. All responses include explicit `Content-Length` and `Connection: close` via `App\Support\Zkteco\AdmsPlainResponse`.

- `GET/POST /iclock/cdata` — init + rtlog/rtstate/tabledata uploads
- `GET/POST /iclock/registry`
- `GET /iclock/getrequest`, `/iclock/getreq`, `/iclock/service/control`
- `POST /iclock/devicecmd`, `/iclock/querydata`
- `GET/POST /iclock/push`, `/iclock/ping`, `/iclock/fdata`, `/iclock/exchange`
- Catch-all `/iclock/{any}`

### Authenticated API (`/api/zkteco/*`, JWT)

- Dashboard: `stats`, `access-events`, `device-status`, `users`, `raw-logs`, `timeline`
- Registration: `registration-options`, `employee-options`, `register-user`, `sync-device-users`, `command-status/{device_sn}/{pin}`, `registration-stats`

### Livewire UI

- Entry points under **Overview**: **ZKTeco ADMS** (`/zkteco/dashboard`) and **Register Users** (`/zkteco/register-user`). Route alias `/dashboard` redirects to `/zkteco/dashboard`.
- All authenticated pages use the hybrid shell (`layouts/app`: sidebar + topbar + light/dark theme) with ADMS-style page content via `x-zkteco.*` components (`app-page`, `panel-card`, `stat-card`, `zk-table`, `pager`, `modal`, etc.) defined in `resources/css/app.css`.
- `/zkteco/dashboard` — 6 accent stat cards, Connected Devices → Endpoint Traffic → Upload Distribution panel row, Sync Users panel (last seen, last user sync command status, last user import when a device is selected), tabbed data tables (Events, Door Status, Users, Raw Logs), activity timeline below tabs, **60s polling**. Dashboard stats (`total_logs`, endpoint/upload aggregates, device discovery) use a **48h raw-log window** (`ZKTECO_DASHBOARD_RAW_LOG_WINDOW_HOURS`) and are **Redis-cached ~45s**.
- **Last Heartbeat** stat card reads the latest `GET /iclock/ping` timestamp and displays it as relative time (e.g. `45 seconds ago`). Falls back to the newest of ping/getrequest if ping rows are absent.
- **Access Events** tab lists user verification events only (`pin > 0`, `event_category = access`). Door/system rtlog rows with `pin = 0` are excluded from this grid (door hardware state remains on the **Door Status** tab via `rtstate`). Pass `include_door_events=1` on the API to include full rtlog history.
- `/zkteco/register-user` — 4 stat cards, 3-step registration wizard with animated connectors, command queue progress (**2s poll on step 2 only**), and registered-user table with edit modal.
- **Register Users ERP data:** Sector, approved device, and employee fields use **typable comboboxes** (`x-zkteco.typable-combobox`) — click to browse the full list, type to narrow (Select2-style UX). Sector options load once on page mount from cached `GET /api/v1/allsectors` (session token via **ERP auth bridge** `erp.auth.token`). Device options load from the local approved-device registry when a sector is selected (client-side filter by name/SN). **Employee options** load the full sector list once on focus or sector change (up to 500 via `GET /api/v1/getEmployeeListSearchinfo?sector_id=`, with legacy fallback when the batch endpoint is empty), then filter **client-side** as the user types — no minimum character count. When typed text matches no employee, the dropdown shows **Register new user** only (any non-empty name). ERP option lists are stored in Livewire component state so typing and pagination do not empty dropdowns. Warning chips appear only for genuine ERP/session failures. **Retry ERP load** clears sector cache after connection errors. When `ERP_AUTH_BRIDGE_ENABLED=true` and `ERP_API_TOKEN` is empty, users must log in through the web form so the bridged JWT is available. Legacy fallback cannot filter by sector — the UI shows an inline amber note. **Device PIN** for ERP employees = numeric suffix of `emp_id` (e.g. `emp-1904` → `1904`). New users get the next global `max(pin)+1` unless a manual PIN is set. If the employee already exists on the selected device, the form shows **Update on Device**; otherwise **Register & Sync**.
- **Attendance Requests grid:** Employee name resolves without stacking long ERP waits. Order: **local `erp_employees` mirror** (designation/department/sector from 15-min sync) → **ERP Redis by PIN** (`lookupEmployeeProfilesByIds`, UI timeout `ERP_API_UI_TIMEOUT` default 5s) → **single batched `resolve-pin`** for pins still missing a name → **`zkteco_device_users`** → optional name-based sector list (Redis-cached under `erp.sector_employees.{tokenHash}.{sectorId}`). Local mirrors fill designation/department even when a device-user name already exists. Failed resolve-pin results are negatively cached (`ERP_API_NEGATIVE_CACHE_TTL`, default 120s). If resolve-pin returns HTTP 500 on Linux ERP hosts, check that hrm uses `App\Services\ZKTeco\ZktecoPinResolverService` (folder casing `ZKTeco`) and that route `integration.zkteco.resolvePin` is in the tokenless master-data whitelist. Complete ERP profiles use `erp.employee_profile.{id}`; partials use `erp.employee_profile_partial.{id}`. Sector names use local `erp_sectors` then cached `GET /api/v1/allsectors`. Rows without `sector_id` may still show a sector from the local employee mirror. **Requested Time** always shows both halves as `HH:mm / HH:mm`, or `HH:mm / no out time yet` when `requested_out_time` is null.
- **Attendance Requests filters:** Optional filter panel above the grid uses **Apply filters** / **Clear** (draft fields use `wire:model.defer`). ERP-backed typable comboboxes for employee name, designation, and department load options **on focus** (sector-scoped when a sector is selected; full list up to 500 employees otherwise). Typing narrows the list client-side without Livewire round-trips. Selecting an employee auto-fills designation and department (user can change them). Sector combobox filters cached sector list client-side; changing sector clears employee selection and reloads employee/metadata option caches. **Date range** uses a single flatpickr range input (maps to `date_from` / `date_to` on apply). DB-backed filters: employee ID (exact), sector, date range, status. Grid polling (`wire:poll.visible.60s`) is scoped to the table panel only so filter typing does not re-run ERP enrichment. Combobox clear uses an in-field **X** icon when the input has text.

## Device user import (Queue Sync)

Dashboard **Queue Sync** uses **force refresh**: any pending/sent user-query commands for the device are superseded, then fresh read-only query commands are queued on both `getrequest` and `service_control` channels.

Commands queued (device ignores unsupported variants):

| Command | Firmware |
|---------|----------|
| `DATA QUERY tablename=user,fielddesc=*,filter=*` | SenseFace 3A / Security PUSH (primary) |
| `DATA QUERY USERINFO` | Legacy PUSH (when `ZKTECO_USER_SYNC_INCLUDE_USERINFO_QUERY=true`) |

The device polls `/iclock/getrequest` or `/iclock/service/control`, then returns users via one or more of:

- `POST /iclock/querydata` (`type=tabledata`, `tablename=user`)
- `POST /iclock/cdata?table=tabledata&tablename=user`
- `POST /iclock/cdata?table=USERINFO` (tab-separated `PIN=`, `Name=`, etc.)

**Command delivery (Security PUSH):** Commands are delivered **only** when the device polls `GET /iclock/getrequest` (or `GET /iclock/service/control` on some firmware). `GET /iclock/ping` must return `OK` only — it is a heartbeat during bulk upload, not a command channel. Do not embed `C:` command lines in `GET /iclock/cdata` init responses.

**Init handshake:** `GET /iclock/cdata?options=all&PushOptionsFlag=1` must receive `registry=ok`, `RegistryCode`, a **separate** stable `SessionID` (not equal to `RegistryCode`), `RequestDelay=5`, `TransTables` (default `User Transaction`, overridable via `ZKTECO_TRANS_TABLES`; `Transaction` is force-included unless `ZKTECO_ALLOW_ATTENDANCE_SUPPRESSION=true`), and when the device sends `PushOptionsFlag=1`, the server must respond with `PushOptions=RegDeviceType,FingerFunOn,...` (not echo `PushOptionsFlag=1` back). Misconfigured init keeps the device in a cdata/ping loop without ever polling `getrequest`.

**Security PUSH token:** Device computes `token = MD5(RegistryCode + SerialNumber + SessionID)` (lowercase hex) and sends `Cookie: token=...` on every request. The server echoes the incoming token in `Set-Cookie` on init/registry/push/ACK responses — never overwrite with `RegistryCode` alone.

**Primary user response path:** After `DATA QUERY tablename=user`, SenseFace often returns users via **`POST /iclock/cdata?table=tabledata&tablename=user`** (not only `querydata`). Per-device upload counts remain available via dashboard API/service helpers; the Sync Users panel shows last seen, last user sync command status, and last import only.

`ZktecoDeviceUserImportService` upserts into `zkteco_device_users`. cdata uploads must be acked with `user=<count>`, `USERINFO=<count>`, or `transaction=<count>` (not plain `OK`). **Single-line ACK bodies must not include a trailing CRLF** (e.g. `transaction=2` is 13 bytes, not 15). Responses must include explicit `Content-Length`, matching `application/push` Content-Type when the device sends `Accept: application/push`, and echo the device `token` cookie — otherwise SenseFace re-uploads the same transaction rows indefinitely and never polls `getrequest`. `POST /iclock/querydata` transaction uploads are acked with `transaction=<count>` (not `OK`).

> **Hard rule — every table-upload ack echoes the token.** `rtlog`, `rtstate`, `tabledata` and `options`
> acks all pass `sessionCookieHeaders()`. A missing cookie here is not cosmetic: the device rejects the
> ack, re-sends the same batch forever, and stops polling `getrequest`, so **attendance goes silent right
> after one successful upload** while Hikvision (a separate intake) keeps working. Regression test:
> `ZKTecoIclockTest::test_rtlog_upload_ack_echoes_the_session_token`.
>
> Applies equally to the **fallthroughs**, not only the typed branches: `queryData`'s non-transaction tail
> and `fdata` both return a bare body today only because they were overlooked. Regression test:
> `ZktecoAccessDeliveryTest::test_the_querydata_fallthrough_echoes_the_token_cookie`.

> **Hard rule — an ingestion failure must never be a 5xx.** A 5xx is the single response that guarantees
> the terminal retries the same batch, so a row that throws wedges it permanently. `handleCdataPost` guards
> each ingest block, and `ingestAccessEvents` guards each `recordFromAccessEvent` call, because the events
> are already upserted and the raw body is retained — the attendance row is a replayable projection.
> `cdata()` carries a last-resort guard that logs `zkteco.cdata_unhandled_exception` and still acks.
>
> **`ERROR` is reserved for exactly one meaning:** nothing could be parsed for a table the device expects to
> be stored. That contract makes the device re-send a genuinely unreadable batch, and no guard may swallow
> it. Regression tests: `ZktecoAccessDeliveryTest::test_an_unparseable_tabledata_reply_still_asks_the_device_to_resend`
> and `::test_an_rtlog_upload_still_acks_when_attendance_writing_fails`.
>
> Acknowledging a stored batch is safe **only** because `rawLogLifecycle->record()` writes the body before
> processing and `body_purged_at` is set only on success. Replay with
> `zkteco:repair-attendance-requests` (day rows) or `zkteco:backfill-analytics`.

- No `DATA UPDATE` or `DATA DELETE` commands are sent during sync — physical device users are never removed.
- Imported users inherit `sector_id` from the approved device registry row in `new_attendance_devices`.
- After a successful user import tied to an active query, local rows whose PINs are absent on the device are **soft-deleted** (`deleted_at`, `status=deleted`); they remain visible in the Users tab with a **Deleted** badge. Re-import restores them if the device sends the PIN again. **Manual delete** from Register User / Dashboard sets `status=deleted`, soft-deletes the row, queues device delete commands, and **does not** restore the user on the next device import while those delete commands exist (prevents deleted users reappearing as active before the device removes them).
- Sent user-query commands are auto-acked when import succeeds (some firmware never POST `devicecmd` for queries).
- `employee_id` is set to `pin` on first import; existing ERP mappings are preserved on re-sync.

**Troubleshooting:**

- ADMS server URL on the device must be `http://<host>:8111/iclock` (include `/iclock` path; not the old adms-api port unless that is intentional).
- nginx must serve `/iclock` with `gzip off` and `fastcgi_buffering off` (see `deploy/nginx.conf`) so plain ACK bodies are not compressed or buffered.
- If the device dumps transaction backlog on every connect, temporarily set **both** `ZKTECO_ALLOW_ATTENDANCE_SUPPRESSION=true` and `ZKTECO_TRANS_TABLES=User` in `.env` (revert **both** once `getrequest` polling is healthy). Safety guard: `ZKTECO_TRANS_TABLES=User` alone no longer disables attendance — the server force-includes `Transaction` unless `ZKTECO_ALLOW_ATTENDANCE_SUPPRESSION=true`.
- Within 1–2 minutes of a healthy connection, Raw Logs should show `GET /iclock/getrequest` hits.
- If you see only repeated `GET /iclock/cdata` + `ping` with **zero** `getrequest`, the device is stuck in init — check init response (`PushOptions` when `PushOptionsFlag=1`), verify ACK `Content-Length` matches body (no trailing CRLF), and **power-cycle** the SenseFace (full power off/on) after server deploy — soft reboot may leave a stuck upload thread with an old token.
- **Punches stopped after one successful upload** (rtlog arrives once, then silence while Hikvision keeps
  working): check the rtlog ack for a `Set-Cookie: token=…` header. A missing token cookie makes the
  terminal retry that same batch forever and never poll `getrequest`. After deploying the fix, a **full
  power-cycle** is required — the stuck upload thread survives a soft reboot.
- **Outbox bounded per device:** the poll expires `DATA UPDATE user` rows the terminal never collected
  (`ZKTECO_USER_SYNC_EXPIRE_MINUTES`, default 60), so a rename sweep can no longer leave thousands of
  undeliverable writes pending forever. Repeated writes for one employee also collapse to a single pending
  row per delivery channel, newest wins.
- **Rename retries are name-scoped:** `ZKTECO_RENAME_REQUEUE_MAX_ATTEMPTS` counts attempts at **one specific
  `Name=` value**, not name writes per employee. A guard that counted all writes made a terminal with history
  permanently un-renameable (new names reached Hikvision, none reached ZKTeco). See
  [`DEVICE_USER_SYNC.md`](DEVICE_USER_SYNC.md) §6a.
- **Legacy long names may be un-storable:** a name written before the simple format
  (`Md Nazrul Islam Liton (#1 · emp-100)` — 32 bytes, non-ASCII `·`) exceeds the 24-byte ASCII budget, so firmware
  may refuse or truncate it. If a terminal shows an old-format name, treat a re-push as the fix rather than
  debugging the device.
- **Command form is not settled — verify before switching:** person writes are sent as
  `DATA UPDATE user\tPin=…\tName=…`. ZKTeco's own command reference documents `DATA UPDATE USERINFO` for person
  records, and the repo has no vendor source for the `user` form. A terminal that acknowledges the command but keeps
  the old name is the symptom. Do **not** change the form for the whole roster on a hunch — run
  `php artisan zkteco:name-probe <pin> --device=<serial>` first: it pushes one name, queries that user back, and
  prints PASS/FAIL plus the ack return code. It only ever touches one PIN.
- Queue Sync → command status `queued (awaiting getrequest poll)` until the device polls; `sent (getrequest)` only after a real `getrequest` hit in Raw Logs.
- After command delivery, expect user payload on `POST /iclock/cdata` (`tabledata/user`) and/or `POST /iclock/querydata` within ~30–60s.
- `POST /iclock/devicecmd` confirms the device executed a delivered command.
- Repeat clicks always re-queue (force refresh).
- Machines, Admin, and Settings Livewire pages share the same `app-page` + `zk-*` design system.
- `layouts/zkteco.blade.php` is retained as reference only (not wired at runtime).

## Registry rules

- Sector required on device approval (ERP sector list via `ErpApiClient`)
- One approved ZKTeco device per sector
- Attendance HR approval checks device registry state via `AttendanceDeviceRegistryService::deviceApprovalStateForAttendanceRequest()`

## Transaction backfill

On `getrequest` / `service/control`, stale rtlog triggers `DATA QUERY tablename=transaction` via `DeviceCommandQueue::queueTransactionsQueryIfRtlogStale()` using `config/zkteco.php` stale/cooldown/expire settings.

After changing access-event ingestion rules, re-parse stored raw logs:

```powershell
docker compose -p attendance exec api php artisan zkteco:backfill-analytics
```

Upserts by `event_hash`, so face/fingerprint rows are added without duplicating existing records.

## rtlog access-event ingestion

`ZktecoAnalyticsIngestionService` parses tab-separated rtlog lines from `POST /iclock/cdata?table=rtlog`, `POST /iclock/cdata?table=tabledata&tablename=transaction`, and `POST /iclock/querydata` transaction responses. All paths use `ZktecoEventTimeParser` (supports `time=` and `time_second=` since 1999-07-07 epoch) and create attendance via `recordFromAccessEvent()` only — **do not** call a second legacy rtlog parser on querydata (that caused wrong dates and `00:00:00` times when `time_second` was present without `time=`).

User verification events require **`pin > 0`** (ZKTeco spec: `pin = 0` means no user identified). Common verify types: `1 = Fingerprint`, `15 = Face`, `200 = System` (door/system events only).

App timezone defaults to `Asia/Dhaka` (`APP_TIMEZONE` / `config('app.timezone')`). Device `time=` / decoded `time_second` values are **Bangladesh civil wall clock** — stored as naive timestamps and used directly for `request_date`. Do **not** invent attendance punches from server `now()` / `created_at` when device time is missing; access-event ingest skips those lines and logs a warning.

`POST /iclock/cdata?table=rtlog` attendance is created only via the analytics ingest → `recordFromAccessEvent()` path (no second legacy `submitDeviceRtlog` merge on the same upload).

Door/system rtlog rows (`pin = 0`, event codes 100–255) are **not** stored in `zkteco_access_events`; use the **Door Status** tab (`rtstate` uploads) for hardware state.

## Retention and data lifecycle

### Ingest-time optimization

`ZktecoRawLogLifecycleService` tiers raw log storage:

| Tier | Endpoints | Behavior |
|------|-----------|----------|
| `heartbeat` | `GET /iclock/ping`, `getrequest`, `service/control` | Metadata only — no `raw_body` or headers |
| `slim` | `GET /iclock/cdata` init, empty-body registry/devicecmd | Query params only |
| `full` | `POST` rtlog/rtstate/tabledata/querydata | Full body stored until processed |

After successful parsing (access events, door status, user import, attendance merge), attendance repair runs for the packet PINs, then `raw_body` is nulled (`processed_at` / `body_purged_at` set). Transaction/rtlog bodies are kept when ingest created **0** events or PIN repair failed. Metadata rows are deleted after a grace period (default 48h) by lifecycle cleanup, which also runs the 14-day repair job first and **aborts** if repair fails.

`--employee-id` on `zkteco:repair-attendance-requests` accepts comma-separated PINs so ingest can repair one packet in a single Artisan call.

### Dashboard maintenance panel

On `/zkteco/dashboard`, the **Database Storage** progress bar is always visible. Expand **Show details** to inspect table sizes and queue **Run daily prune** (permission `zkteco.dashboard.maintenance`, granted to Super Admin by default).

Dashboard action:

| Action | What it does |
|--------|----------------|
| **Run daily prune** | After GitHub apply, open **`/zkteco-pc.php`** once (resets php-fpm opcache). Do not use `/zkteco-prune-console.php`. Confirm on that page forks `php artisan zkteco:prune-data` (same as `ZKTECO_PRUNE_SCHEDULE`, default 03:15): backfill leftover packets, repair attendance skip enrich (abort if date repair fails), delete raw logs older than 2 days, cleanup old telemetry, purge stored bodies, then `VACUUM ANALYZE`. Stay on `/zkteco-pc.php` until done or the rose abort line appears. Preview lists row deletes and stored-body nulls. Refuses if a prune is already queued or running. Aborted box always shows a rose reason line (Redis `abort_reason`, or a stale-worker fallback) and start time when present. Allocated database size drops only after Super Admin **`/zkteco-vr.php`**. Footer SHAs are not a worker reload; production php-fpm uses `opcache.validate_timestamps=0` and compiled views hash by path. Timeline pink/rose stacks are iClock `/iclock/querydata`, not prune abort. |
| **Reclaim disk** | Super Admin **`/zkteco-vr.php`** when devices are quiet: forks `zkteco:reclaim-raw-log-disk --force` (`VACUUM FULL`, 30s lock timeout). Stay until `done` or rose `failed`. A brief 502 is possible only if the lock is acquired. Do not use `/zkteco-vd.php`. Do not overlap prune. |

CLI still supports optimize / older-than-days / leftover-body purge via `ZktecoDatabaseMaintenanceService` and `zkteco:cleanup-raw-logs`. Those are not separate dashboard buttons.

Never deleted by these tools: `zkteco_device_users`, attendance devices, attendance requests, or user/role tables.

### Scheduled CLI maintenance

```powershell
php artisan zkteco:cleanup-raw-logs
php artisan zkteco:prune-data
```

- `zkteco:cleanup-raw-logs` — hourly (repair 14 days skip master-sync/enrich, then processed metadata + heartbeat rows + leftover `raw_body` purge for processed or event-linked rows; `VACUUM ANALYZE` when bodies were nulled). Aborts if repair fails.
- `zkteco:prune-data` — daily at `ZKTECO_PRUNE_SCHEDULE` (default 03:15, `withoutOverlapping`): backfill only unlinked transaction/rtlog/rtstate bodies (per-log ingest failures are skipped), then repair 14 days skip master-sync **and skip enrich**, then delete raw logs older than **2 days**, lifecycle cleanup, leftover/unparsed body purge, and `VACUUM ANALYZE` only. Dashboard Preview uses the same retention windows and also counts stored bodies. `pg_database_size` drops only after Super Admin `/zkteco-vr.php`. The bar chip **Stored bodies** is `raw_body IS NOT NULL`. Aborts if the backfill query dies or date repair fails; the bar shows the abort reason. `--pretend` does not backfill or write.
- `zkteco:reclaim-raw-log-disk` — on demand from **`/zkteco-vr.php`** (`--force`). PostgreSQL `VACUUM (FULL, ANALYZE) "zkteco_raw_logs"` with `lock_timeout=30s`. The page shows `done` or rose `failed` (lock timeout / CLI error) plus the CLI log. Can 502 the site only until the exclusive lock is released. Not part of daily prune. Do not use `/zkteco-vd.php`.
- `zkteco:restore-shifted-event-times` — one-shot leftover mixed-packet past-shifts: restore `event_time` from `payload.device_time_raw` only when stored civil day is **before** raw civil day **and** raw civil day is on or before `recorded_at` civil day (does **not** undo ahead-of-receive clamp). Then run existing `zkteco:repair-attendance-requests --force --days=14 --skip-enrich --skip-master-sync` from `/zkteco-pc.php` or CLI. Repair still does **not** delete a row whose events still sit on that day. Do not mass-delete holiday-tagged days.
- `zkteco:repair-attendance-requests` — every `ZKTECO_ATTENDANCE_REPAIR_INTERVAL_MINUTES` (default 15) with `--force --days=` from `ZKTECO_ATTENDANCE_REPAIR_DAYS` (default 14); disable with `ZKTECO_ATTENDANCE_REPAIR_ENABLED=false`. When `ZKTECO_ATTENDANCE_REPAIR_MASTER_SYNC_ENABLED=true` (default), the job syncs ERP sectors/employees/departments/designations into local tables. When `ZKTECO_ATTENDANCE_REPAIR_ENRICH_ENABLED=true` (default), it also backfills null `sector_id`, warms Redis ERP pin/employee profiles, **name-backfills designation/department when resolve-pin returns a name but null metadata**, and upserts complete profiles into the local `erp_employees` mirror. Cap pins per run with `ZKTECO_ATTENDANCE_REPAIR_ENRICH_MAX_PINS` (default 150). Use `--skip-master-sync` / `--skip-enrich` for narrower runs. Future civil days are penalized in scoring; exact in-clock early-exit does not lock a future `request_date` when another in-window day also matches. **Receive-time clamp** (default on): when all matching access events have `event_time` civil day ahead of `recorded_at`, shift request + events back by the common delta (`ZKTECO_ATTENDANCE_REPAIR_CLAMP_RECEIVE_TIME=true`). For both-wrong future clusters (request + events after today, `created_at` today/yesterday), run once with `--clamp-future` (or set `ZKTECO_ATTENDANCE_REPAIR_CLAMP_FUTURE=true` only for a short maintenance window — default **false**).
- `zkteco:audit-attendance-dates --days=14` — counts future `request_date`, `punch_after_receive` (event day ahead of receive day), day mismatches vs access events, and requests with no events.
- `zkteco:sync-erp-master-data` — on-demand full master-data sync (`--force` / `--pretend`).

### Attendance date verification (ops)

```powershell
# Confirm app tz
docker compose -p attendance exec api php -r "require 'vendor/autoload.php'; `$app=require 'bootstrap/app.php'; `$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo config('app.timezone');"

# Audit anomalies
docker compose -p attendance exec api php artisan zkteco:audit-attendance-dates --days=14

# Preview / apply repair (receive-time clamp is on by default)
docker compose -p attendance exec api php artisan zkteco:repair-attendance-requests --pretend --days=14 --skip-enrich --skip-master-sync
docker compose -p attendance exec api php artisan zkteco:repair-attendance-requests --force --days=14 --skip-enrich --skip-master-sync
docker compose -p attendance exec api php artisan zkteco:repair-attendance-requests --force --clamp-future --days=14 --skip-enrich --skip-master-sync
```

Ingest guard: when device `time=` civil day is ahead of raw-log receive day, access events are day-shifted (`ZKTECO_CLAMP_RECEIVE_TIME=true`) **keeping the device clock** (industry ADMS practice: do not rewrite HH:MM to receive time). Packet-wide **batch delta** (latest device civil day − receive day) applies only when **every** punch in the upload is strictly after the receive civil day, so multi-day ahead dumps keep relative spacing. Mixed dumps (any punch on or before receive day) return delta 0 and shift **only** the ahead days — they must not move a real Aug 9 punch to Aug 8. Log line: `ZKTeco: clamped event_time to recorded_at day`. Original device stamp is stored in event `payload.device_time_raw` when day-shifted. `event_hash` is computed from the **pre-shift** device time. Same-day punches ahead of `recorded_at` are **stored as-is for audit** but **do not count toward attendance** when `event_time > recorded_at + grace` or `event_time > now() + grace` (`ZKTECO_CLAMP_FUTURE_EVENT_SECONDS`, default 120). Live machine merge and repair rebuild share that rule so transaction-dump clones (e.g. yesterday’s `13:42` re-dated to today) cannot set premature outs. Premature outs still on rows are also cleared by repair sanitize vs `now()`.

ADMS init (`iclock.init_options`) includes `TimeZone` (default `+06:00`, env `ZKTECO_ADMS_TIMEZONE`) and `SyncTime` (default `3600`, env `ZKTECO_ADMS_SYNC_TIME`) so SenseFace can sync wall clock from the server. After deploy, re-init/reboot the device and confirm LCD date/time. Ops should also enable NTP on the terminal.

Repair rebuilds in/out with last-punch-wins for **unshifted live** events (earliest live in; last later live `rtlog` punch = out; single-event days keep `requested_out_time = null`). Empty/legacy `source` is treated as live. **Day-shifted** events (`payload.device_time_raw` with a different civil day) never set In or Out. When **any** usable unshifted live exists that civil day, a `querydata` dump punch does **not** set In and does **not** set out unless it is an explicit exit (`in_out_status === 1`). Querydata-only or only-shifted days are **not** last-punch-wins: repair discards them (`[discard-dump-replay]`). Pending `zkteco` / `zkteco_daily_span` leftovers are deleted; mixed / approved / android rows keep the record with in/out cleared. Unique dump clocks and skip-day clones are discarded the same way. Rebuild **skips** punches with `event_time > now()+grace` or `event_time > recorded_at+grace`. Occupied-day unique merge keeps destination out when dest already has out; dest-day usable events overlay in (and out only if dest had none). Sanitize always runs **after** rebuild/clamp in the same pass: clear outs ahead of server `now()`, and promote a mid-morning “out” to **in** (clearing out) when **in** falls in `00:00–01:00` on the same day. After repair shifts `event_time`, `event_hash` is recomputed using `payload.device_time_raw` when present.

After GitHub updater writes `.zkteco-backend-sha`, the scheduler runs `zkteco:repair-after-deploy-sha` every minute (`ZKTECO_ATTENDANCE_REPAIR_AFTER_DEPLOY_SHA`, default true). On SHA change it runs `zkteco:repair-attendance-requests --force --days=` (config 14) `--skip-enrich --skip-master-sync` and writes `storage/app/.zkteco-attendance-repaired-sha`. That heals **attendance data** only; php-fpm class reload is separate (`ResetOpcacheOnDeploySha` on the next HTTP request, or Super Admin `/zkteco-pc.php`). No transfer zip / updater image change is required.

Leftover mixed-packet past-shifts (stored day earlier than `device_time_raw`, and raw day on or before receive day): run `zkteco:restore-shifted-event-times --force --days=14`, then `zkteco:repair-attendance-requests --force --days=14 --skip-enrich --skip-master-sync`. Do not mass-delete days tagged as holidays — a day with no real punch must not have in/out, but overtime punches on those dates are real.

Configure in [`config/zkteco.php`](../config/zkteco.php) (production-ready defaults; `.env` overrides optional):

| Setting | Default in config | Env override (optional) |
|---------|-------------------|-------------------------|
| `clamp_receive_time` | `true` | `ZKTECO_CLAMP_RECEIVE_TIME` |
| `clamp_future_event_seconds` | `120` (attendance ignore grace vs `now()` / `recorded_at`) | `ZKTECO_CLAMP_FUTURE_EVENT_SECONDS` |
| `iclock.init_options.TimeZone` | `+06:00` | `ZKTECO_ADMS_TIMEZONE` |
| `iclock.init_options.SyncTime` | `3600` | `ZKTECO_ADMS_SYNC_TIME` |
| `attendance_out_min_gap_minutes` | `0` (debounce; last-punch-wins) | `ZKTECO_ATTENDANCE_OUT_MIN_GAP_MINUTES` |
| `dashboard.transaction_query_stale_seconds` | `300` (minimum) | `ZKTECO_TRANSACTION_QUERY_STALE_SECONDS` or alias `ZKTECO_TRANSACTION_STALE_SECONDS` |
| `dashboard.transaction_query_cooldown_seconds` | `900` (minimum) | `ZKTECO_TRANSACTION_QUERY_COOLDOWN_SECONDS` |
| `dashboard.raw_log_stats_window_hours` | `48` | `ZKTECO_DASHBOARD_RAW_LOG_WINDOW_HOURS` |
| `attendance_repair.clamp_receive_time` | `true` | `ZKTECO_ATTENDANCE_REPAIR_CLAMP_RECEIVE_TIME` |
| `attendance_repair.clamp_future` | `false` | `ZKTECO_ATTENDANCE_REPAIR_CLAMP_FUTURE` |
| `attendance_repair.after_deploy_sha` | `true` | `ZKTECO_ATTENDANCE_REPAIR_AFTER_DEPLOY_SHA` |
| `raw_log.heartbeat_mode` | `slim` | `ZKTECO_RAW_LOG_HEARTBEAT_MODE` |
| `raw_log.purge_body_after_ingest` | `true` | `ZKTECO_RAW_LOG_PURGE_BODY_AFTER_INGEST` |
| `raw_log.processed_metadata_grace_hours` | `48` | `ZKTECO_RAW_LOG_PROCESSED_GRACE_HOURS` |
| `raw_log.heartbeat_retention_hours` | `48` | `ZKTECO_RAW_LOG_HEARTBEAT_RETENTION_HOURS` |
| `retention.raw_log_days` | `2` | `ZKTECO_RAW_LOG_RETENTION_DAYS` |
| `retention.access_event_days` | `90` | `ZKTECO_ACCESS_EVENT_RETENTION_DAYS` |
| `retention.device_status_days` | `14` | `ZKTECO_DEVICE_STATUS_RETENTION_DAYS` |
| `retention.command_days` | `14` | `ZKTECO_COMMAND_RETENTION_DAYS` |
| `retention.default_purge_days` | `30` | `ZKTECO_DEFAULT_PURGE_DAYS` |
| `retention.schedule` | `03:15` | `ZKTECO_PRUNE_SCHEDULE` |
| `retention.prune_enabled` | `true` | `ZKTECO_PRUNE_ENABLED` |
| `retention.purge_unparsed_bodies_on_prune` | `true` | `ZKTECO_PRUNE_PURGE_UNPARSED_BODIES` |

Remove legacy `ZKTECO_*` lines from `.env` if they still use pre-lifecycle values — those override config defaults.

`php artisan zkteco:backfill-analytics` only re-parses rows that still have `raw_body` set.

## Production server rollout (receive-time date fix)

After deploying the updated API image and running `php artisan config:clear`:

```powershell
# Confirm timezone
docker compose -p attendance exec api php -r "require 'vendor/autoload.php'; `$app=require 'bootstrap/app.php'; `$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo config('app.timezone');"

# Baseline audit (expect punch_after_receive > 0 on affected devices)
docker compose -p attendance exec api php artisan zkteco:audit-attendance-dates --days=14

# Preview receive-time repair (default on; no --clamp-future needed for Aug-5 rows)
docker compose -p attendance exec api php artisan zkteco:repair-attendance-requests --pretend --days=14 --skip-enrich --skip-master-sync

# Apply one-shot repair
docker compose -p attendance exec api php artisan zkteco:repair-attendance-requests --force --days=14 --skip-enrich --skip-master-sync

# Re-audit; punch_after_receive should drop toward zero for corrected clusters
docker compose -p attendance exec api php artisan zkteco:audit-attendance-dates --days=14
```

New punches are corrected at ingest when device civil day is ahead of receive day. The 15-minute scheduler runs receive-time clamp automatically (`ZKTECO_ATTENDANCE_REPAIR_CLAMP_RECEIVE_TIME=true` default).

### Designation / department dashes (ERP metadata)

The Attendance Requests grid shows **—** for designation and department when ERP resolve-pin returns a **name** but **null designation/department** (common when the employee has no **approved EmployeeFacility** in hrm). This is separate from receive-time date clamping.

The scheduled repair **enrich** phase (default on) now:

1. Warms resolve-pin cache (`refetchIncomplete: true` for incomplete profiles).
2. Name-backfills designation/department via sector employee list when a name exists but metadata is missing.
3. Upserts complete profiles into local `erp_employees` for offline grid display.

Repair log lines include `metadata_backfills` and `metadata_still_incomplete`. Pins still incomplete after enrichment log: `Metadata still incomplete pin=N name=... (check ERP approved EmployeeFacility)`.

**Ops fix for persistent dashes:** In hrm HRM, open the employee (e.g. Sirajul Islam / `emp-101`) and ensure an **approved EmployeeFacility** with designation, department, and sector. Then re-run repair or wait for the 15-minute scheduler:

```powershell
docker compose -p attendance exec api php artisan zkteco:repair-attendance-requests --force --days=14
docker compose -p attendance exec postgres psql -U workspace -d attendance-automation -c "SELECT pin, name, designation_name, department_name FROM erp_employees WHERE pin=2;"
```

The grid presenter also name-backfills incomplete metadata on render (same ERP data requirement).

## Smoke verification

```powershell
curl "http://127.0.0.1:8111/iclock/cdata?SN=TEST&options=all"
curl -X POST "http://127.0.0.1:8111/iclock/cdata?SN=TEST&table=rtlog" -d "pin=1\tverifytype=15\tevent=0\ttime=2026-06-16 08:00:00"
docker compose exec api php artisan test --filter=ZKTeco
```
