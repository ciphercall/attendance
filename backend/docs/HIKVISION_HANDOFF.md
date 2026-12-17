# Hikvision DS-K1T343EFWX Integration — Commissioning Record

Last updated: November 12, 2026

Target project: **attendance-automation** (Laravel + Blade/Livewire attendance and access-control application)

Target device: **Hikvision DS-K1T343EFWX MinMoe face/fingerprint/PIN terminal**, firmware **V4.48.0_build260128**

Device serial: **GR9698632**

Companion documents: [`HIKVISION_PUSH_SDK.md`](HIKVISION_PUSH_SDK.md) — protocol contract, endpoints, deployment and troubleshooting. [`DEVICE_USER_SYNC.md`](DEVICE_USER_SYNC.md) — attendance ingestion, repair and event pull.

---

## 1. Status: commissioned and producing attendance

The integration is **live**. A punch on the terminal produces a `hikvision_access_events` row and
updates `new_attendance_requests`, which is what the Attendance Requests grid reads.

Two independent transports feed the same normaliser:

| Transport | Direction | Status |
| --- | --- | --- |
| `POST /Event` (PushSDK push) | device → platform, real time | working |
| `POST /ISAPI/AccessControl/AcsEvent` (pull) | platform → device, every 5 min | working |

The pull path exists because push alone was not enough to diagnose or recover: it reads the
terminal's own event log over the command channel, so attendance works even when push fails and
punches already stored on the device are recoverable.

## 2. What was actually wrong (root causes, in the order they were found)

Each of these was a real defect, not a configuration mistake. They are recorded because the
symptoms were misleading.

### 2.1 Rejected device requests returned a 500 HTML page

`EnsureHikvisionAuthenticated::finish()` and `encrypted()` type-hinted `Illuminate\Http\Response`,
but the controller returns `JsonResponse`. Every rejected request threw a `TypeError` and returned
a 500 HTML page instead of the spec's 401 JSON envelope. The terminal cannot parse HTML, so it
never saw a valid error and retried — a driver of the AuthInfo/Login storm.

Fixed: both methods and `handle()` now accept `Response|JsonResponse`.

### 2.2 Every rejection was silent

`HikvisionEventIngestionService::ingestPayload()` returned early at four points with no log line,
and a request rejected by middleware wrote no raw-log row at all. An unmapped event was
indistinguishable from an event that never arrived. This is why commissioning stalled for so long.

Fixed: every rejection logs `hikvision.event_skipped` with a reason (`no_event_time`,
`no_employee`, `not_access`, `device_not_approved`), and middleware rejections are journalled with
status 401 and logged as `hikvision.request_rejected`.

### 2.3 The terminal clock was a day behind

The first captured event was stamped `2026-11-10 13:00:26` for a punch made on 2026-11-11. Later,
raw `Event` rows arriving at 12:17 on 2026-11-12 produced parsed events stamped
`2026-11-11 15:16:53` — roughly 21 hours behind.

The receive-time clamp only shifts events **ahead** of the receive day; it deliberately does not
rewrite a punch that is behind, because that would invent attendance. So a slow clock parks
punches on the wrong day.

**Operational requirement:** the terminal must run NTP. Manual correction drifts back.

### 2.4 Employee 1904 was not enrolled on the terminal

The application cannot push ZKTeco face/fingerprint templates to Hikvision — only PIN, card and
keypad password are cross-vendor. Employee 1904 needed a local face/fingerprint/card enrolment
plus a user record with Employee No. exactly `1904`.

Symptom while unenrolled: access-major events (`5/21`, `5/22`) with **no** employee number, which
is what a failed or unbound authentication looks like.

### 2.5 The diagnostics panel hid the evidence

It showed only the latest 10 raw logs, and `CommandRequest` every 5 seconds buries any `Event` row
within a minute. It also never loaded `payload`, so the raw body could not be inspected.

Fixed: 50-row window, endpoint filter chips, a per-device **Pull events** button, and an inspector
that decrypts and decodes the stored body.

### 2.6 An out-only punch was discarded, so the day never appeared

`AttendanceRequestWorkflowService::mergeDailySpanRequest()` returned without saving when an
out-direction punch had no existing row. Hikvision terminals routinely report the first punch of
the day as a check-out, so a mapped, approved punch was dropped silently and the whole day stayed
invisible in Attendance Requests. The symptom looked like "attendance is always check-in": the
first punch became `in`, and every later punch had nothing to extend because the row was recreated
each time.

Fixed: the first Hikvision punch is promoted to `requested_in_time` and logged as
`hikvision.out_only_promoted_to_in`. ZKTeco keeps its existing out-only rule - it owns its own
semantics and must not be changed by a Hikvision fix.

### 2.7 The Register Users list stayed empty for Hikvision

ZKTeco writes its device-user row **at queue time** (`DeviceCommandQueue::queueUserRegistration`),
so its list populates the moment an operator clicks Register. Hikvision only wrote the row when the
device **acknowledged** the `user_setup` command, and `handleCommandResult()` had no `user_setup`
case at all. A missed ack - or a command queued before that path existed - left the list
permanently at "0 total" even though the employee was enrolled and punching.

Fixed: the row is written when the sync is queued, with status `pending`, mirroring ZKTeco; the ack
promotes it to `active`. A row stuck at `pending` therefore means the device never acked the
`user_setup` - check `hikvision_device_commands` for that employee.

## 3. Verified working

- `AuthInfo` 200, `Login` 200 with `commandInterval: 5`, `errorDelay: 30`.
- `CommandRequest` polling every ~5 seconds.
- `Event` uploads reach the application and are parsed.
- A real punch produces `employee_no` + `employee_id`, category `access`, major/minor `5/75`.
- Attendance rows are written and visible in Attendance Requests.
- `hikvision:pull-events` queues an `acs_event` command that the device answers.
- A punch produces one `(employee_id, request_date)` row with both in and out; a Hikvision punch on a ZKTeco day becomes `mixed` and keeps the machine in.
- `hikvision:repair-attendance-requests --force --days=14` rebuilds in/out from stored events and backfills days that were dropped before the out-only fix.
- Register Users lists Hikvision device users with their sync state, and the stat cards and per-PIN command queue follow the selected device's vendor.

## 4. Known tradeoffs (accepted, not defects)

- **Fixed challenge.** Cloudflare lowercases response header names; the terminal requires the
  canonical `My-Custom-Challenge`. A static value plus a Cloudflare Response Header Transform Rule
  keeps the public URL working. Consequence: the challenge does not rotate, so a captured
  `My-Custom-Auth` can be replayed. Clear `auth.static_challenge` when the terminal can use a
  non-proxied endpoint.
- **HTTP payload encryption disabled** (`encryption.enabled = false`). The tunnel provides HTTPS;
  bodies are JSON. Re-enable after the terminal is stable.
- **PushSDK password is a committed code default** (`HikPushKey2026`). Keep the repository private, or
  set `HIKVISION_PUSH_PASSWORD` with `HIKVISION_PUSH_ALLOW_ENV_OVERRIDE=true`.
- **`/iclock/*` (ZKTeco) has no token verification.** Pre-existing, unchanged by this work.

## 5. Remaining follow-ups

1. **Enable NTP on the terminal** so the clock cannot drift back (see 2.3).
2. **Confirm the login storm stopped.** If AuthInfo/Login stay frequent, Cloudflare is not
   returning `My-Custom-Challenge` on `CommandRequest` responses. Measure with:
   `SELECT endpoint, count(*) FROM hikvision_raw_logs WHERE created_at > now() - interval '10 minutes' GROUP BY endpoint;`
3. **Remove the temporary diagnostics panel** once satisfied — see §12 of
   [`HIKVISION_PUSH_SDK.md`](HIKVISION_PUSH_SDK.md) for the checklist.

---

## 6. Implemented architecture

### 6.1 Protocol endpoints

All routes are registered under the `api` middleware group from `routes/hikvision.php`.

Base path: `/iot/{DEVID}/global/0-global/model/service/operate/PUSH/`

| Operation | Method | Auth |
|---|---|---|
| `AuthInfo` | POST | None; returns challenge, salt, iterations, isDataEncrypt, securityVersion |
| `Login` | POST | Challenge + PBKDF2 login password |
| `CommandRequest` | POST | `My-Custom-Auth` |
| `CommandResult` | POST | `My-Custom-Auth` |
| `Event` | POST | `My-Custom-Auth` |
| `Logout` | POST | `My-Custom-Auth` |
| `UpgradeData` | POST | `My-Custom-Auth`; success envelope, no upgrade is served |
| `UpgradeStatus` | POST | `My-Custom-Auth`; success envelope |
| `GET /iot/health` | GET | Public health JSON |

The device serial is the `{DEVID}` segment. No Device ID is configured on the PushSDK tab.

### 6.2 Authentication

- `AuthInfo` returns a 64-hex challenge, 64-hex salt, 500 PBKDF2 iterations, `isDataEncrypt: false`, `securityVersion: []` in commissioning.
- Login password is `PBKDF2-HMAC-SHA256(hex(SHA256(username + salt + password)) + challenge, salt, iterations, 64 bytes)` encoded as **128 hex characters**.
- A previous bug returned only 64 hex characters; fixed in `fa9f85c`.
- `My-Custom-Auth` is `hex(SHA256(hex(SHA256(username + salt + password)) + challenge))`.
- Challenges are single-use and atomically consumed/locked per device.
- Login lockout: 5 failed attempts, 60-second lock.
- Fixed challenge mode is active for the Cloudflare public URL.
- Every authenticated response returns `My-Custom-Challenge`; without it the device cannot chain
  and re-runs AuthInfo+Login before each poll.

### 6.3 Encryption

- HTTP payload encryption is **disabled for commissioning**; bodies are JSON over HTTPS.
- The crypto implementation remains in `HikvisionCrypto` for later re-enablement (AES-128/256-CBC, PBKDF2 key, IV/random query parameters).
- Re-enable only after the terminal is stable; the static challenge workaround is separate.

### 6.4 Data model

New additive tables; no existing ZKTeco table was altered:

| Table | Purpose |
|---|---|
| `hikvision_devices` | PushSDK device profile: serial, attendance device link, salts, challenge, password, lock state, last seen, `settings.last_event_pull_at` |
| `hikvision_raw_logs` | Raw request headers, payload, payload size, content type, response status, processing state |
| `hikvision_device_users` | Per-device person data: employee number, name, card, password, face, fingerprints |
| `hikvision_access_events` | Parsed events with unique event hash, employee mapping, category, major/minor, in/out, payload |
| `hikvision_device_commands` | Server-to-device command outbox: UUID, URL, data format, status, acks |
| `device_user_templates` | Canonical credential templates: vendor, type, finger id, source device, hash |
| `device_user_sync_states` | Per-employee/per-device sync status and timestamps |

Migration `2026_11_11_000006` adds `response_status` to `hikvision_raw_logs`.

### 6.5 Event ingestion and attendance

- Event hashes deduplicate replays.
- Numeric Hikvision employee numbers map to ERP employee IDs; non-numeric values fall back to `emp_id`.
- Events are stored first, then fed to attendance only when:
  - the event is classified as access,
  - the employee is mapped,
  - the Hikvision device is approved and has a sector.
- Attendance writes use the existing `AttendanceRequestWorkflowService` with vendor `hikvision`:
  - new row: `device_type = hikvision`, `request_type = hikvision_daily_span`
  - same-day ZKTeco + Hikvision activity merges to `mixed`
  - the existing unique `(employee_id, request_date)` row is preserved
- The ZKTeco path is unchanged; Hikvision is an additive vendor.

### 6.6 Cross-device user sync

- PIN/employee number, card number and keypad password: cross-vendor.
- Face and fingerprint: same-vendor only; no template conversion exists between ZKTeco and Hikvision.
- Hikvision face sync is picture-based; ZKTeco face uses vendor templates.
- ZKTeco fingerprint templates cannot be converted to Hikvision templates; physical re-enrollment is required.
- The application stores canonical templates and syncs:
  - ZKTeco → other ZKTeco devices
  - Hikvision → other Hikvision devices
  - portable credentials across both vendors
- Device User Sync UI queues the target devices and shows the credential capability matrix.

### 6.7 UI

- **Attendance Devices**: Hikvision row, vendor badge, PushSDK profile drawer, approval/sector.
- **Register Users**: Hikvision terminals are selectable alongside ZKTeco.
- **Device User Sync**: employee selection, target devices, capability matrix, sync state.
- **Attendance Requests / Reports**: Hikvision filter and KPI, mixed-device rows.
- **Hikvision Diagnostics (temporary)**: readiness, key/source, migrations, device rows, login attempts/locks, a 50-row raw-request table with endpoint filter chips and a per-device **Pull events** button, a payload inspector that decrypts and decodes the stored body, parsed access events, config-cache reset and credential reset.
  - URL: `https://attendance.ciphercall.dev/machines-attendance/hikvision-diagnostics`
  - Permission: `attendance.devices.view`
  - Temporary commissioning page; remove after sign-off.

### 6.8 Deployment

- The existing production updater polls `main`, applies files, runs `php artisan migrate --force`, rebuilds caches and restarts the queue.
- No new environment variables are required.
- All `2026_11_11_*` migrations must show **Ran** in the diagnostics panel.
- If the updater is not applying, check the updater container/log and the `.zkteco-auto-update-sha` stamp.

---

## 7. Reference

### Key application commits

| Commit | Change |
|---|---|
| `3feb569`–`d23add4` | Initial Hikvision schema, protocol, ingestion, sync, UI, docs |
| `fa9f85c` | Correct PBKDF2 login hash length (128 hex characters) |
| `d8d7a89` | Keep Login response strictly OTAP-compliant |
| `bb0456d` | Fixed challenge mode and Cloudflare canonical header workaround |
| `27e2d9c` | Remove AuthInfo/Login route throttle |
| `5ebff6a` | Attendance write path: rejection logging, receive-time clamp, `device_time_raw` |
| `7ac2e4d` | `hikvision:repair-attendance-requests` (merge-only) + schedule |
| `0f9e976` | Readiness requires a mapped access event and the repair schedule |
| `d004bfd` | Event pull: `hikvision:pull-events`, `AcsEvent` normaliser, pagination |
| `b1a5b3c` | Schedule the pull; answer `UpgradeData`/`UpgradeStatus` |
| `d9b73f1` | 401 logging, 50-row panel window, endpoint filter, Pull button |
| `34d5f69` | Return a 401 envelope instead of a 500 page on a rejected request |

### Key configuration

- `config/hikvision.php`:
  - `auth.username = admin`
  - `auth.password = HikPushKey2026`
  - `auth.static_challenge = 3866745b5f45fa63dd22e2402364b9edf7702c4da4af4eccffb7a65867db521b`
  - `encryption.enabled = false`
  - `events.pull_enabled = true`, `pull_interval_minutes = 5`, `pull_days = 1`, `pull_max_pages = 10`
  - `attendance_repair.enabled = true`, `days = 14`, `clamp_receive_time = true`
  - `raw_logs.skip_endpoints = ['CommandRequest']`
- Cloudflare Response Header Transform Rule:
  - Match: `starts_with(http.request.uri.path, "/iot/")`
  - Set `My-Custom-Challenge` = the same static value.
- Terminal PushSDK:
  - HTTPS, `attendance.ciphercall.dev`, port 443, User Name `admin`, Password `HikPushKey2026`.
- Terminal time: **NTP enabled**, timezone GMT+06:00. Manual correction drifts back.

### Useful commands and URLs

- Diagnostics: `/machines-attendance/hikvision-diagnostics`
- Health: `/iot/health`
- Readiness: `php artisan hikvision:readiness --json`
- Key preview: `php artisan hikvision:push-key --show`
- Credential reset: `php artisan hikvision:reset-credentials`
- Pull events: `php artisan hikvision:pull-events --pretend --days=1` then without `--pretend`
- Repair attendance: `php artisan hikvision:repair-attendance-requests --pretend --days=14`
- Explain one terminal end to end: `php artisan hikvision:doctor --device=GR9698583`
- Heal delete/re-register links: `php artisan attendance:repair-device-links --dry-run` then without
- Backfill employee/device sectors: `php artisan attendance:backfill-sectors --dry-run --days=90` then without
- Migration status: `php artisan migrate:status`
- Production updater log: updater container log / `CHECK-UPDATER.bat`

### Known limitations and risks

- Fixed challenge: captured `My-Custom-Auth` headers can be replayed; this is a commissioning workaround, not the long-term design.
- PushSDK password is committed in `config/hikvision.php`; keep the repository private and rotate via environment when convenient.
- Face/fingerprint templates cannot be converted between ZKTeco and Hikvision; physical re-enrollment is required.
- The temporary diagnostics panel and its credential-reset action are for commissioning only and must be removed.
- A terminal clock **behind** the receive day is not corrected: the clamp only shifts events ahead of the receive day, because rewriting a past punch would invent attendance. NTP is the fix.
- `CommandRequest` heartbeats are not journalled (`raw_logs.skip_endpoints`); liveness lives on `hikvision_devices.last_seen_at`. Rejections are always journalled regardless.

## 8. Device lifecycle, employee mapping, and sector ownership

Three rules now govern a terminal, and every lookup that used to bypass them has been routed through `HikvisionDeviceResolver`:

**Identity is the serial, not a foreign key.** `hikvision_devices.attendance_device_id` is a cache. `register()` rewrites it on every contact, and `attendanceDevice()` / `forAttendanceDevice()` fall back to `device_identifier`/`device_sn` and heal the cache when it is stale. Removing a device from the Attendance Devices page soft-deletes the registry row, so a re-registration restores the **same id** and keeps the roster and event history attached. `new_attendance_devices` has a unique index on `(device_type, device_identifier)`; the migration dedupes older duplicates first.

**A terminal number is not an employee id until it matches one.** Resolution order: `erp_employees.erp_employee_id` (must exist) → `pin` → `emp_id` → the device roster's `employee_id`. The source is stored on the event (`mapping_source`). A number that matches nothing is stored with `skip_reason = no_employee` and writes no attendance, so a terminal-local numbering scheme can no longer write punches onto an unrelated employee.

**Attendance belongs to the employee, the punch location belongs to the device.** `new_attendance_requests.sector_id` is the employee's ERP sector; `device_sector_id` records which terminal/sector the punch came from. Team Attendance and the reports filter on the employee sector, so an employee may punch at any approved terminal in any sector. The device-approval check uses `device_sector_id` (falling back to `sector_id` for old rows), so a cross-sector punch is not flagged as ineligible.

**Every gate is recorded.** `hikvision_access_events.skip_reason` holds `no_employee`, `not_access`, or `device_not_approved` for a rejected punch and stays NULL for a recorded one. The diagnostics page lists both the reason and the mapping source. A punch that was skipped before the device was approved is re-evaluated if the same item is delivered again, so approval does not require a resend from the terminal.

**A punch that was skipped is not lost.** `event_hash` still de-duplicates; the difference is that a duplicate whose stored row has a `skip_reason` is re-evaluated instead of acknowledged and forgotten.

**Roster delivery is bounded.** One command poll returns 50 commands (`HIKVISION_COMMAND_LIMIT`), commands live 120 minutes before expiring (`HIKVISION_COMMAND_TTL`), an uncollected command of the same kind is replaced rather than stacked, bulk sync skips users the device already acknowledged, and `hikvision:prune` deletes failed command rows older than `HIKVISION_COMMAND_RETENTION_DAYS`. The Device User Sync KPIs show the live pending backlog and failures from the last 24 hours only.
