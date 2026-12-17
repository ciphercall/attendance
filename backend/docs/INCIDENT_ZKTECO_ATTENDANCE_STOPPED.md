# ZKTeco attendance has stopped arriving — incident handoff

**Written:** 2026-12-09
**Updated:** 2026-12-09 (later same day, after production deploy + diagnostics-page fix)
**Repo:** `attendance-automation` (branch `main`; the diagnostics-page fix in §7a and this doc update were local/uncommitted when written — confirm `git status` before continuing)
**Device:** ZKTeco SenseFace 3A, serial `VGU6251500098`
**Status:** Attendance outage UNRESOLVED; root cause not confirmed. Production deploy was completed on 2026-12-09 (code + migration already done; `PermissionSeeder`, cache clears and `queue:restart` then ran successfully). The diagnostics page was deployed but returned HTTP 500 because of a local code bug (`last_seen_at` does not exist on `new_attendance_devices`); a fix is verified locally (10/10 `DiagnosticsPageTest` on a fresh Postgres DB) and is **pending production deploy**.

Read this whole file before touching anything. Several plausible-sounding theories below are already
disproven, and at least two of them cost hours in the previous session.

---

## 1. The symptom, exactly

- Attendance stopped arriving from `VGU6251500098`.
- The user's account: it stopped **just after a morning check-in succeeded** — i.e. at least one punch
  was received, then nothing.
- The user has **power-cycled the device**; it did not recover.
- On 2026-12-07 to 2026-12-08 the user ran an **employee sync across all devices** which removed some
  users from the terminal, and deployed name changes. The outage is roughly concurrent with that work.
- **The app reports the device as online.** Note what that actually means — see §5.
- **Attendance is not the only complaint.** Names also did not fully apply on the ZKTeco terminal
  (some rows `Name applied`, some `Not applied`), and Hikvision biometric harvest never worked.

## 2. Device configuration — verified by the user, do not re-litigate

| Setting | Value |
|---|---|
| Server / ADMS address | `https://attendance.ciphercall.dev` |
| Port | `443` |
| Protocol | HTTPS |

This **eliminates two theories** that were pursued at length:

- **Wrong hostname.** Ruled out. The device dials the correct host.
- **HTTP 301 redirect.** Ruled out. `http://attendance.ciphercall.dev/*` does return `301 → https` (from
  Plesk's nginx, not Cloudflare — HTTPS responses carry no `cf-ray`), and ZKTeco firmware does not
  follow redirects on POST. But the device is on 443/HTTPS, so it never hits the redirect.
  **Do not build an nginx exemption for `/iclock/` on this evidence.**

## 3. What is actually deployed — confirmed on 2026-12-09

The production update has now been completed in two parts:

1. The server manager deployed the current code and ran the migration on 2026-12-09.
2. The operator then ran, successfully and separately:
   - `php artisan db:seed --class=PermissionSeeder --force`
   - `php artisan config:clear && php artisan view:clear && php artisan route:clear`
   - `php artisan queue:restart`

After that update, SenseFace `VGU6251500098` was still reported as showing no attendance.

The diagnostics route is deployed (it no longer 404s), but opening `/admin/diagnostics`
returned HTTP 500. That was not a missing deploy step: `DiagnosticsPage::devices()` selected
`last_seen_at` from `new_attendance_devices`, a column that table never had. The verified local
fix is described in §7a and still needs to be deployed to production.

The earlier stale-CSS evidence from 2026-12-08 remains a warning to check the deployed revision
with `git log --oneline -1` on the server. Do not assume the frontend assets match the newest
commit unless the server-side build output has been verified. If the diagnostics page looks
unstyled or old after the §7a fix is deployed, rebuild assets with `npm ci && npm run build`,
then clear caches and restart the queue again.

## 4. Was it the Dec 7 changes? — checked, and the answer is nuanced

Verified with `git log` against the ingestion files
(`AdmsController.php`, `ZktecoAnalyticsIngestionService.php`, `AttendanceRequestWorkflowService.php`,
`ZktecoDeviceSession.php`):

**None of the nine commits on 2026-12-07 touched the ingestion path.** They covered the ERP
employee-facility directory, display names, sector labels, rename re-push, Hikvision model capture and
biometric propagation. The only commits on those ingestion files are from 2026-12-08 and later.

So the parse-and-store code was **unchanged** across the outage boundary. The Dec 7 work is a strong
candidate for the **name** problem, and only a timing coincidence for the **attendance** problem.

### A related wrong turn, recorded so it is not repeated

An earlier claim in the previous session was: *"renaming didn't cause it, but the rename batch created a
large delayed upload that exposed it."* **That mechanism does not exist.**

`DATA QUERY` replies arrive on `/iclock/querydata`, and `ZktecoAnalyticsIngestionService` marks their
source as `querydata`. `AttendanceRequestWorkflowService::isDumpSource()` treats `querydata` as a dump,
and `mergeDailySpanRequest()` deliberately refuses to create a day row for a dump:

```php
if (! $request && $isDump) { return; }
```

So a backlog flush through `querydata` can **never** produce attendance. A large delayed rtlog flush has
no code path here.

## 5. What "online" proves — and what it does not

`ZktecoDevicePresence::isOnline()` (`app/Services/ZKTeco/ZktecoDevicePresence.php:69`) is:

```php
$lastSeen !== null && $lastSeen->gt(now()->subMinutes($minutes ?? $this->onlineMinutes()));
```

where `lastSeen` is derived from **any** row in `zkteco_raw_logs` for that serial, within a 48h lookback.

Consequences:

- The badge is true if the terminal made **any** request in the last 2 minutes — including a bare
  `/iclock/getrequest` command poll.
- Therefore **"online" and "no attendance" are a coherent state**, not a contradiction. The device is
  talking (probably polling) and its punches are not becoming rows.
- It also means the terminal *is* reaching the app, so pure network unreachability is unlikely.

## 6. Live hypotheses, ranked

Each has a distinct fingerprint. The new diagnostics page renders all of them (see §7).

| # | Hypothesis | Fingerprint | Notes |
|---|---|---|---|
| 1 | **Terminal polls but no longer uploads** | `zkteco_raw_logs` shows only `/iclock/getrequest`, no `cdata`/`querydata`/`fdata` | Fits "online but nothing arrives". Cause would be device-side (its own upload switch/state), not code. |
| 2 | **Uploads arrive, parse to zero events** | `cdata` rows with a body and `processed_at IS NULL` | Parser requires a literal `pin` key plus `time` or `time_second` (`looksLikeAccessEventFields()`, `ZktecoAnalyticsIngestionService.php:334`). A different shape fails **silently**. This was hit twice in the previous session. |
| 3 | **Stored but discarded downstream** | events exist, `event_category != 'access'`, or `event_time > now()` | `recordFromAccessEvent()` returns silently in four places; one is `isUnusableMachinePunchTime()`, which drops **every punch stamped ahead of server time** — exactly what a power-cycled terminal with a drifted clock produces. |
| 4 | **PINs no longer map to employees** | events exist, PINs absent from `erp_employees` | `resolveEmployeeId()` is literally `return $pin > 0 ? $pin : null` — no mapping, no `zkteco_device_users` join. The 2026-12-07/08 sync changed the roster (719 → 617). |
| 5 | **Registry write fails before ingestion** | see §8 | `record()` runs on every iclock request, *before* any handler. |
| 6 | **Stale deployment** | none of the new log keys ever appear | See §3. |

Hypothesis 2 is the previous session's bet, based on having hit it personally. It is **not confirmed** and
the parser must not be modified until a real body is seen.

## 7. The unblocking step: `/admin/diagnostics`

Built in commits `1a94b80`..`efd5f8f`. Read-only. Permission `admin.diagnostics.view`; super admins
bypass permission gates.

Three panels:

1. **Delivery** — arrivals per endpoint with counts and last-seen; the 20 most recent uploads with byte
   count and whether they produced rows; a banner when the terminal is not reaching us at all; and a
   warning when **only** `/iclock/getrequest` is arriving.
2. **Ingestion** — access events, attendance requests, count of punches stamped ahead of the server
   clock, count of PINs with no ERP employee (with a sample), and events by category.
3. **Application log** — bounded tail (last 512 KB via `fseek`, never `file()`), level and keyword
   filters, credential values masked, and a "last written at" so a stopped log is visible.

### Deploy sequence (matters — the page degrades gracefully but is blind without the migration)

```bash
git log --oneline -1                                  # what is actually there
php artisan migrate --force                           # adds response_status + response_preview
php artisan db:seed --class=PermissionSeeder --force  # adds admin.diagnostics.view
npm ci && npm run build                               # fixes the stale CSS found in §3
php artisan config:clear && php artisan view:clear && php artisan route:clear
php artisan queue:restart                             # workers otherwise keep running old code
```

Then open `/admin/diagnostics`, select `VGU6251500098`, window **7 days** (the outage spans Dec 7), and
record:

1. The per-endpoint arrival table.
2. For the most recent upload: byte count, `processed` badge, HTTP status.
3. The "Punch stamped ahead of server" count.
4. The "PINs with no ERP employee" count and its sample.

**These four numbers select one row of §6.** Nothing else needs guessing after that.

## 7a. Diagnostics page returned HTTP 500 — root cause found, fix verified locally, deploy pending

After the 2026-12-09 production update (§3), opening `/admin/diagnostics` returned a server
**500** ("This page could not be loaded", reference `2026-12-09 13:36`). The device was not
involved; the diagnostics page itself was broken in production.

**Root cause (confirmed by reading the schema):** `DiagnosticsPage::devices()` selected
`last_seen_at` from `new_attendance_devices`. That column does not exist:

- `2026_06_16_140000_create_attendance_core_tables.php` creates `new_attendance_devices`
  with `device_sn`, `device_identifier`, `device_name`, `device_type`, `sector_id`,
  `registered_users_count`, `status`, timestamps — no `last_seen_at`, and no later migration
  adds one.
- Only `hikvision_devices` (`2026_11_11_000001_create_hikvision_tables.php`) and
  `mobile_fcm_tokens` have a `last_seen_at` column.
- The `AttendanceDevice` model (`$table = 'new_attendance_devices'`) does not list
  `last_seen_at` as fillable/cast either — `last_seen_at` belongs to the Hikvision model.

Selecting a non-existent column in production PostgreSQL throws, so the whole Livewire page
500'd before any panel could render.

**Fix (local, verified, not yet deployed):**

- `app/Livewire/Admin/DiagnosticsPage.php` — `devices()` now selects only existing columns
  (`id`, `device_identifier`, `device_sn`, `device_name`, `status`, `sector_id`) and derives
  `last_seen` from `zkteco_raw_logs` (`max(created_at)` grouped by `device_sn`), which is the
  same arrival source `ZktecoDevicePresence` uses. No migration needed.
- `tests/Feature/DiagnosticsPageTest.php` — added regression test
  `test_page_renders_when_attendance_devices_table_has_no_last_seen_at_column`.

**Verification:** `DiagnosticsPageTest` passed **10/10 (30 assertions)** against a freshly
migrated Postgres test database (`migrate:fresh` clean, including the device and
response-column migrations), run in the project's Docker `api` service. Note for whoever
re-runs tests: without a `DB_DATABASE` override the container uses its `.env` Postgres
volume, which may predate the `model` column migration; use a fresh test database (or run the
usual CI/test setup) instead of trusting that stale volume. The temporary test database was
dropped afterwards.

**Deploy this fix to production first (before the §7 reading):**

```bash
# after committing/pushing the two changed files and pulling on the server:
git log --oneline -1
php artisan view:clear && php artisan config:clear && php artisan route:clear
php artisan queue:restart   # optional for this page-only fix, harmless

# only if the page still looks stale/unstyled afterwards:
npm ci && npm run build
php artisan config:clear && php artisan view:clear && php artisan route:clear
php artisan queue:restart
```

Then reload `/admin/diagnostics`, select `VGU6251500098`, 7-day window, and record the four
numbers from §7.

**Do not reboot the terminal before that reading.** A power-cycle was already tried without
recovery, and rebooting first destroys the "before" evidence. Correct order: capture the
diagnostics reading → reboot the terminal → do a test punch → refresh diagnostics and compare.

## 8. Two defects already identified and fixed in main (deployed 2026-12-09)

Both are real and were found by reading code, not speculation:

1. **`record()` ran unguarded before every handler.** `ZktecoRawLogLifecycleService::record()` executes
   before any controller logic and calls `registerZktecoDevice()`. Any exception there returns a **5xx
   before ingestion**, and a 5xx is the one response that makes a terminal retry the same body forever.
   Now wrapped and logged as `zkteco.device_registration_failed`.
2. **A rejected fingerprint could never retry.** Unrelated to attendance but shipped in the same round:
   a rejected `fingerprint_setup` fell into the generic person-conflict handler, which reads
   `UserInfo.name` — a field a fingerprint payload does not contain — found nothing, and returned. Fixed
   by enqueueing `FingerPrint/Delete` then the same `SetUp`.

## 9. Things that look broken but are not

Do not spend time on these:

- **Cron/badges:** `ZktecoDevicePresence` reporting online is correct behaviour (§5).
- **Two pre-existing `ZKTecoIclockTest` failures** in the `transaction=1` ACK path. Verified to fail
  identically on untouched `HEAD` before being declared out of scope. Do not "fix" them as part of this.
- **`Pint` complaints** on `DeviceUserSyncPage.php` and `DeviceUserSyncStatusService.php`
  (`fully_qualified_strict_types`) pre-exist on `HEAD`.
- **A `PROBE-ONLY` device row and two null-SN raw-log rows** may exist in production. The previous
  session created them with reachability probes and flagged them for cleanup:
  ```sql
  DELETE FROM zkteco_raw_logs WHERE device_sn IS NULL OR device_sn = 'PROBE-ONLY';
  DELETE FROM attendance_devices WHERE device_identifier = 'PROBE-ONLY';
  ```

## 10. Codebase facts that are easy to get wrong

- **The app is push-only.** ZKTeco polls `/iclock/*`; the server never dials a device. `hikvision_devices`
  has **no `ip` or `port` column** — the `ip` on `hikvision_raw_logs` is the *incoming* address.
- **`zkteco_raw_logs` stores the request body and, since `1a94b80`, our response.** `body_purged_at` is
  set only after a **successful** ingest, so an unparsed body survives and is replayable.
  `processed_at IS NULL` with a non-empty body is the canonical "arrived and produced nothing" signal.
- **`resolveEmployeeId()` does no mapping** (§6 row 4).
- **Timezone:** `recordFromAccessEvent` anchors to `config('app.timezone')`; the future-stamp guard is
  `isUnusableMachinePunchTime()`.
- **Logging is `stack` → `single`**, i.e. `storage/logs/laravel.log` (fall back to `laravel-*.log` if a
  deployment ever switches the channel to `daily`).
- **Production DB is PostgreSQL** (`DB_CONNECTION=pgsql`). Any SQL written for the operator must use
  `interval 'N hours'`, not MySQL's `DATE_SUB`.

## 11. New log keys to search for

Added in this round so the silent paths became searchable:

| Key | Meaning |
|---|---|
| `zkteco.rtlog_parsed_zero` | Non-empty upload produced zero events. Logs body size, line count, the field names the parser saw, and a masked first line. **This is the one that names hypothesis 2.** |
| `zkteco.attendance_skip` | A stored event did not become attendance. `reason` ∈ `no-pin-time`, `not-access-category`, `day-shifted`, `clock-skew`. |
| `zkteco.device_registration_failed` | Registry side effect failed during logging. |
| `zkteco.cdata_unhandled_exception` | Last-resort catch in `cdata()`; request was still ACKed. |
| `zkteco.attendance_write_failed` | Attendance projection threw for one event. |

## 12. Honest status of the other complaints

Not solved, and not currently being worked on:

- **Names on the ZKTeco terminal.** Partial. Some rows applied, some not. The attempt cap and the
  name-scoped guard are in `main`; `php artisan zkteco:name-probe <pin> --device=VGU6251500098
  --syntax=both` was written to settle which command form the firmware accepts and **has never been run**.
  Separately: every name observed in production was ≤ 24 bytes while the configured budget is 40 — check
  `config('zkteco.device_name_max_bytes')` on the server after a `config:clear`, because a stale `24` in
  `.env` is not fixable from code.
- **Hikvision biometric harvest.** Structurally blocked, not a bug: `FDSearch` returns a `faceURL` and
  the push-only app cannot fetch it. Inline images work only if the firmware returns them. The
  `resolveEmployeeId`/`face harvest: captured N; skipped: …` line has still never been reported.
  Faces are portable; **fingerprints between units remain unproven** — a rejected one now retries (§8),
  which removes one known cause but proves nothing.

## 13. Recommended order of work for the next agent

1. Deploy the §7a diagnostics-page fix. The production code/migration/`PermissionSeeder`/queue
   restart are already done (§3); the only missing piece is this page fix. After deploy, confirm
   `/admin/diagnostics` loads instead of 500ing. Do this before touching the terminal or any
   other code — nothing else is worth doing first.
2. Run the four-number reading in §7 (device `VGU6251500098`, 7-day window). **Do not reboot the
   terminal before this reading**, and do not change parser/logic code before it either. Two of
   the six hypotheses cannot be distinguished without it.
3. Act on the single hypothesis it selects:
   - **H1 (poll-only):** device-side upload settings; check the terminal's upload switch and the
     server-side `TransTables` (config force-includes `User Transaction` unless
     `ZKTECO_ALLOW_ATTENDANCE_SUPPRESSION=true`).
   - **H2 (parse-zero):** widen `looksLikeAccessEventFields()` to the field names logged by
     `zkteco.rtlog_parsed_zero` — a small change *once the real body is visible*.
   - **H3 (stored, discarded):** if `clock-skew`/future-stamp dominates, correct the terminal
     clock (power-cycle drift is the prime suspect) before considering the 120s grace; if
     `not-access-category`, inspect the stored payload's event code before touching the mapping.
   - **H4 (PIN orphan):** PIN/roster reconciliation against `erp_employees` (data fix, not a
     parser change).
   - **H5 (registry):** fix `registerZktecoDevice()` from the logged exception; ingestion is
     already guarded.
   - **H6 (stale deployment):** complete §3/§7a deploy steps and re-read.
4. Only after the reading: reboot the terminal, do a test punch, and refresh diagnostics to
   compare before/after.
5. Run `php artisan zkteco:repair-attendance-requests` to rebuild day rows from stored events — it is
   merge-only, and it recovers whatever the outage lost **provided the events were stored**
   (punches that only ever arrived as `querydata` dumps never create day rows, by design).
6. Then, and only then, return to names and biometrics (§12).

## 14. Known trap in this repo

`React`/`npm run build` alters `public/build/manifest.json`. Revert build churn out of commits rather
than shipping it, unless the deploy genuinely needs new assets. Also: `hrm`'s `.gitignore` does not
exclude `node_modules/`, so workspace-wide searches need explicit `--glob` exclusions.

## 15. Root cause found (2026-12-09) — user-row resend loop wedged the upload queue

The §7 diagnostics reading settled it, and it is **none of the six §6 rows**: the terminal is
uploading, and what it is uploading is **not attendance**.

**Reading (device `VGU6251500098`, 24h window):**

- `/iclock/getrequest` 15,602 hits, `/iclock/cdata` **17,168 hits** — the terminal is very much
  talking. H0 "poll-only" is dead.
- Recent uploads: `/iclock/cdata`, **141 bytes**, `no rows`, HTTP 200, and the same body every
  ~5 seconds:
  `user uid=941 cardno= pin=2344 password= group=1 starttime=0 endtime=0 name=Md Shamim Mia
  (#2344 - emp-2344) privilege=0 disable=0 verify=0`
- `/iclock/querydata` and `/iclock/devicecmd` last seen 2026-12-08 19:27 — the queue never gets
  past the user upload to deliver a transaction query.

**Cause:** `AdmsController::looksLikeUserTabledata()` matched only `user pin=`. SenseFace 3A
leads the row with **`uid=`**, so:

1. the upload was not recognised as a user-table reply,
2. `tabledata`/`user` still `expectsStorage`, but `$synced === 0`,
3. §10's deliberate guard replied **`ERROR`** ("ask the device to re-send"),
4. the terminal re-sent the identical 141-byte batch every few seconds, forever,
5. its upload queue never drained, so punches behind it never arrived.

This is why the outage lines up with the **Dec 7–8 rename/sync**: pushing names to the terminal made
it start reporting user rows, and the reply to those rows is what loops. The `ERROR`-on-zero-rows
guard itself is correct and is pinned by a test — the detector was simply too narrow.

**Fix (in `main`):** the detector now accepts `user (pin|uid)=`. `parseUserTabledata()` already
split on `uid=`, so import then succeeds, the ack becomes `user=1`, and the loop drains.

**Verification:** new regression
`test_cdata_imports_uid_first_user_row_from_senseface` uses the exact 141-byte body above and asserts
`user=1` (not `ERROR`) plus the imported row. Ran `ZktecoDeviceUserSyncTest` + `ZktecoAccessDeliveryTest`
on a fresh Postgres DB: 38/39 pass; the one failure is the pre-existing `DeviceSafeName`
transliteration test, unrelated to this path.

**After deploying:** watch `/admin/diagnostics` — the `pin=2344` cdata repeats should stop within
seconds and `/iclock/querydata` should reappear. Then run `php artisan
zkteco:repair-attendance-requests` to rebuild day rows from any events already stored. If punches
still do not arrive after the loop clears, re-read §6 with the fresh numbers (the hypothesis set is
unchanged, it was just never reached).

## 16. Second loop, found after the §15 deploy — the queue moved on to `biodata`

Deploying §15 worked: the `user uid=` repeats stopped, which also proves the payload is
**tab-separated** (the tab-based parser succeeded). The terminal then revealed what was queued
behind them.

**Reading (post-deploy, same device, 24h):**

- Recent uploads: `/iclock/cdata`, **1,492 bytes**, `no rows`, HTTP 200, same body every ~5s:
  `biodata pin=2344 no=6 index=0 valid=1 duress=0 type=1 majorver=13 minorver=0 format=0
  tmp=apUBEBgEP/4BAA0AAZgGAAjCguIhfEREixRE…`
- `/iclock/querydata` and `/iclock/devicecmd` **still** stop at 2026-12-08 19:27 — the queue has
  never drained past these uploads, so no transaction query has ever been delivered.

**Cause:** two defects stacked.

1. `ingestBiometricRows()` read the template from `template` only and the finger from
   `fingerid`/`finger_id`. The terminal sends the ADMS spelling: **`tmp`** for the template and
   **`no`** for the finger. Every real dump therefore stored nothing.
2. `biodata`/`biophoto` were in the `expectsStorage` list, so `synced === 0` produced **`ERROR`** —
   the same re-send loop as §15. Unlike a user row, a biometric dump is **deterministic**: the
   terminal re-sending the identical bytes can never parse differently, so `ERROR` here is a pure
   infinite loop that blocks attendance behind it.

**Fix (in `main`):**

- `ZktecoDeviceUserImportService::ingestBiometricRows()` reads `tmp` (biodata and biophoto) and
  takes the finger from `fingerid` → `finger_id` → `no` → `index`.
- `AdmsController`: `biodata`/`biophoto` removed from `expectsStorage`. A dump that stores nothing
  now logs `ZKTeco: biometric upload stored nothing` (bytes + preview) and is acknowledged, instead
  of looping. `user`, `transaction` and `userpic` keep the `ERROR` contract.

**Verification:** `ZktecoBiometricHarvestTest` (incl. the new `…adms_field_names…` case replaying
the 1,492-byte shape) and `ZktecoAccessDeliveryTest` (incl. the new no-loop case) pass, together
with `ZktecoDeviceUserSyncTest`: 51 tests, 155 assertions. The only failures are three that also
fail on untouched `HEAD`: two Hikvision propagation tests and the `DeviceSafeName` transliteration
test.

**Residual risk to watch:** the only tables the device is asked to dump are `biodata` and
`biophoto` (`DeviceCommandQueue::queueBiometricQuery`), and both are now non-blocking. If a new
table is queried later, check it is not in `expectsStorage` before shipping it — that list turns any
deterministic parse failure into an attendance outage.

## 17. Verification round for the fix set + the Hikvision face path

Verified on a fresh Postgres database through the Docker `api` service, not on production.

**ZKTeco ingest, pinned by tests**

- `user uid=…` → `user=1`, no `ERROR` (uid-first detector).
- `biodata` with `tmp=` → template stored, ack `biodata=1`.
- `biodata` with an empty `tmp=` → acknowledged, **not** `ERROR` (no loop), with
  `ZKTeco: biometric upload stored nothing` logged.
- `biophoto` accepts `tmp=` as well as `content=`.
- `/admin/diagnostics` renders for a device with a `last_seen_at`-less table **and** for a device that
  has never sent anything.

**Hikvision face path — two real defects found and fixed**

1. **A captured face was pushed to every approved Hikvision terminal, regardless of model.**
   `DeviceUserSyncPage::faceCaptureTargets()` never read `model`, so a JPEG captured for one firmware
   family was sent to terminals that cannot load it — while the same page's note promised "same vendor
   and model". The dialog now requires a target terminal, filters to its model using the harvest path's
   own `modelOfDevice()` rule, shows the reach preview before sending, and names the skipped terminals
   afterwards. `source_device_id` now records the intended model.
2. **A retaken face could never replace the first one.** `queueUserSync()` always emitted `face_setup`
   (`FDSetUp`), and the firmware answers `deviceUserAlreadyExistFace` once an FPID has a face — so the
   second capture, and every later rename that re-sent the stored template, silently did nothing. The
   queue now emits `face_modify` (`FDModify`) when a prior `face_setup` for that employee is `acked`.

Also hardened: `BiometricTemplatePropagationService::propagate()` now fails closed when a non-null
source id does not resolve. It previously read that as "no source" and fanned out to every approved
device of the vendor. The two Hikvision tests that were failing on `HEAD` were passing a **registry**
id where an **attendance** device id was expected, and were relying on that runaway behaviour for their
`targets` count; they now pass the right id and assert the model boundary explicitly.

**Results:** 93 tests / 287 assertions across `ZktecoBiometricHarvestTest`,
`DeviceUserSyncPageTest`, `ZktecoAccessDeliveryTest`, `DiagnosticsPageTest`, `ZktecoDeviceUserSyncTest`.
One failure remains and is pre-existing on untouched `HEAD`: the `DeviceSafeName` transliteration test
(`Jose Garcia` vs `Jos'e Garc'ia`), unrelated to any of these paths.

## 18. Third resend loop: `userpic` — and the rule that ends the class

**Reading (2026-12-10, 24h, still pre-fix):** `/iclock/getrequest` 17,197, `/iclock/cdata` 17,034,
`/iclock/ping` 52, **no `/iclock/querydata`**. Recent uploads: the same **62,363-byte** body every few
seconds — `userpic pin=2344 filename=2344.jpg size=62308 content=/9j/…` — `no rows`, HTTP 200.

**Cause:** `userpic` was listed in `expectsStorage` but had **no parser branch at all**. The upload
fell through to "unrecognized user-import shape", `$synced` stayed 0, and the `ERROR` ack made the
terminal re-send the identical photo forever — the third table in the same class, after `user` rows
(§15) and `biodata` (§16). Each time, the blocked FIFO queue kept every punch behind it.

**Fix (in `main`):** `userpic` is handled explicitly (`ingestUserPic()`): the upload is acknowledged,
the raw row is marked processed so it stops reading `no rows`, and `zkteco.userpic_handled` records the
pin/filename/size. The photo is deliberately **not** stored as a `face` template — a profile picture is
not an enrolment image, and storing it as one would push the wrong picture to every same-model peer.

**The rule now enforced:** only **`user`** and **`transaction`** keep the `ERROR` contract. Those are
the two tables whose content is real data loss if dropped, and whose payload the device can
legitimately re-send. Every other table is deterministic, so an `ERROR` there can only loop. Anything
new that is added to that list must justify why a re-send could possibly succeed.

**Diagnostics now shows the answer without a shell** (§7 surface, extended):
- each recent upload shows `table=…` from its query params, the **ACK we returned** (`ack: ERROR` /
  `ack: userpic=1`), and a `repeating` badge when the same endpoint+size+table appears ≥3 times in the
  window — the loop is visible on one screenshot.
- a **Command outbox** panel lists counts by status and the last 10 commands for the selected
  terminal. A `transaction query` appearing there is the proof the queue drained, which the endpoint
  table alone cannot show.

**Verification:** `ZktecoAccessDeliveryTest` (userpic acked + processed + not stored as a face; a
userpic with no image is not claimed as handled), `DiagnosticsPageTest` (table/ack/repeating/outbox),
`DeviceUserSyncPageTest` (modal interactions below). 52 tests / 160 assertions green.

**Known production caveat:** the `ERROR` ack for `user`/`transaction` is still a loop risk if such a
table is ever added to the queue with a shape the parser rejects. The next reading must distinguish
"queue drained" (querydata returns) from "queue moved to another table" (a new repeating badge).

### 18a. The capture dialog closed when choosing a terminal

The webcam capture dialog added in §17 closed on the first click in the target-terminal selector.
Cause: the selector was rendered as a **sibling above** the camera card, and the card carried
`@click.outside="close()"` — so clicking the selector was a click outside the card, which cancelled
the capture and removed the whole `@if ($capturingEmployeeId !== null)` block.

Fix: the selector lives inside the card, is bound with Alpine (`x-model="deviceId"`, never
`wire:model`, because a Livewire round-trip would re-render while the camera stream is live), and the
backdrop closes on `@click.self` instead of the card on `@click.outside`. Each option carries its own
reach (`data-target-count`, `data-target-names`, `data-skipped-names`), so the preview updates
instantly and the operator still sees which terminals will receive the face. The chosen id is passed
to `saveCapturedFace(..., ?int $deviceId)` and re-validated server-side against the in-scope devices,
so an out-of-scope id cannot queue anything.

Pinned by `DeviceUserSyncPageTest`: the rendered dialog contains no `@click.outside`, contains
`@click.self`, uses `x-model="deviceId"` and not `wire:model`, the chosen terminal selects the anchor,
and a forged id outside the scope queues no command.

### 18b. Capture then refused every send: the terminals report no model

With the dialog fixed, the next state was visible on 2026-12-10: the selector read
`Hikvision GR9698644 — model unknown`, the preview `Model — will reach 0 terminal(s): none.`, and
`Send to terminals` produced *"No approved Hikvision terminal is in scope"* — misleading, because the
devices were plainly listed and selectable.

Cause: `BiometricTemplatePropagationService::modelOf()` reads `new_attendance_devices.model` and falls
back to the registry `hikvision_devices.model`; both are empty for the production units. The
same-model filter therefore matched nothing and `faceCaptureTargets()` returned `[]`, so the send was
refused. The strict rule turned a missing data field into a total feature outage.

Fix: an unknown model sends to **exactly the terminal the operator picked** and to **no peers** — one
explicit target is not a fan-out, and an unknown model is no evidence of compatibility. The dialog now
says "This terminal reports no model, so only it is included — set the model to reach same-model
peers", and the notification repeats it. Pinned by
`DeviceFaceCaptureTest::test_an_unknown_model_sends_only_to_the_chosen_terminal` and
`…dialog_still_reports_one_target`.

**Data fix still worth doing:** populate `model` (attendance row or registry) on the Hikvision
terminals. Until then a capture reaches the chosen terminal only, which is correct but narrow.

### 18c. Model registration — closing the loop

`18b` left a data gap with no way to fill it from the app: `device_info` is never answered in this
environment, and nothing could set a model by hand. That gap is now closed by a first-class workflow
(deployed from `main`, migration `2026_12_10_000001`):

- **`device_models`** — a curated catalogue, unique on `(vendor, name_key)`. Grouping is the point: a
  duplicate or a casing variant would split a fan-out group, so the key is normalised.
- **Assignment** writes `new_attendance_devices.model` **and** `hikvision_devices.model`, records
  `model_source` (`reported` | `manual`), `model_registered_at`, `model_registered_by`, and refuses to cross
  vendors. Bulk is idempotent and reports `updated` / `unchanged` / `wrong_vendor` / `missing` per device.
- **UI** — *Register device models* on Device User Sync multi-selects terminals of one vendor; a nested
  dialog adds a missing catalogue entry and selects it. The capture dialog links to the same dialog for the
  chosen terminal, which is where the red annotation in the 2026-12-10 screenshot pointed.
- **Permission** `attendance.devices.manage_model` gates the action server-side and hides the buttons.
- **The payoff test** (`DeviceModelRegistrationTest::…capture_reaches_every_terminal_of_that_model`) proves
  the workflow end to end: register two terminals to one model, register a third to another, capture once
  with the fan-out ticked, and only the first two are queued.

**Deploy note:** this round needs `php artisan migrate --force` (new table + provenance columns),
`php artisan db:seed --class=PermissionSeeder --force` (new permission) and `npm ci && npm run build`
(the dialogs add Tailwind utilities). Evidence afterwards is a screenshot of the registration dialog and of
the capture dialog reading `will reach N terminal(s)` with the checkbox enabled.

**Follow-up, not built:** rename/retire a catalogue model (devices must follow a rename, and a model in use
must not be deletable), and an automatic retry when a terminal never answers `device_info`.
