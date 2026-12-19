# Plesk Runtime Runbook

> **Superseded for container deployments.** This runbook describes the legacy
> Plesk subscription host. A container deployment (`deploy/`, see
> [`../../deploy/README.md`](../../deploy/README.md)) replaces every manual step
> below: the image entrypoint owns `APP_KEY`, the wait-for-database, and the
> view cache; `queue` and `scheduler` are first-class services; and the fleet
> provisioner owns `migrate --force` / `db:seed --force`. Keep this document
> only as the reference for a host that cannot run containers.

Last updated: November 29, 2026

The legacy production host ran as a Plesk subscription on `attendance.ciphercall.dev`, not as the Docker stack in this repository.
This document is what an operator does by hand on that host. Storage, retention and repair behaviour are
unchanged and documented in [`DATA_LIFECYCLE.md`](DATA_LIFECYCLE.md).

Placeholders used below:

- `<PHP>` — `/opt/plesk/php/8.4/bin/php`
- `<APP>` — the subscription directory that holds `artisan`

## Host

| Item | Value |
|---|---|
| Host | `attendance.ciphercall.dev` |
| PHP binary | `/opt/plesk/php/8.4/bin/php` |
| Docker / container entrypoint | Not used. `RUN_MIGRATIONS` is an entrypoint variable and has no effect here. |
| GitHub auto-updater | Not present. Nothing applies migrations after the code lands. |

Every Plesk task and command below runs as the subscription system user, never as root. The
`docker compose …` and `deploy.ps1` commands in [`DEPLOYMENT.md`](DEPLOYMENT.md) and the README belong to the
Docker stack and do not apply on this host.

## Migrations after every deploy

The deploy hook on this host is `zkteco:repair-after-deploy-sha`. It runs every minute
(`ZKTECO_ATTENDANCE_REPAIR_AFTER_DEPLOY_SHA`, default `true`) and fires the attendance repair **only** when
`.zkteco-backend-sha` changes. It never migrates.

So after **every** deploy, from `<APP>`:

```bash
<PHP> artisan migrate --force
<PHP> artisan optimize:clear
<PHP> artisan queue:restart
```

Until those have run, a new migration stays pending and an `.env` change has no effect: `optimize:clear` is
what drops `bootstrap/cache/config.php`.

`queue:restart` is not optional. A `queue:work` process is long-lived and keeps every class it already loaded in
memory; a deploy replaces files but the running worker keeps executing the old ones. The symptom is a queued
feature failing with a *class it should have* while the same code works in the browser — for example
`Undefined constant App\Models\ErpEmployee::STATUS_TERMINATED` on the Device User Sync page's **Sync ERP
employees** button, or a device sync job that throws on a column that already exists. `queue:restart` asks the
workers to exit after the current job; the supervisor (Laravel Toolkit Queue tab, or the Plesk cron form) starts
fresh ones that load the new code. Toggling the worker off/on in Plesk has the same effect.

If the apply step writes no SHA stamp at all, the hook prints `No backend deploy SHA yet; skip.` (the
`ZktecoDeployStamps` reader falls back to `.zkteco-auto-update-sha`). Run
`<PHP> artisan zkteco:repair-after-deploy-sha --force` once after such a deploy.

## Composer changes

`composer.lock` is tracked and the deploy runs `composer install`, so a `composer.json` change without a
regenerated lock fails the deploy with *Required package "…" is not present in the lock file*. Regenerate the
lock on a workstation, never on the server, and commit both files together:

```bash
composer update <package> --with-dependencies --no-scripts
git add composer.json composer.lock
```

Never delete `composer.lock` on the server to get past it: without a lock, `composer install` behaves like
`composer update` and re-resolves every dependency (`laravel/framework`, `livewire/livewire`, `tymon/jwt-auth`,
…) to the newest matching version, which is how a working app breaks after a deploy.

`plesk/ext-laravel-integration` is the Laravel Toolkit's own package. The toolkit needs it in the app (it is
what the Queue tab drives), and a git deploy replaces the app directory, so it must stay in the repository's
`composer.json` **and** lock — a server-side install alone is lost on the next deploy.

## Employee reconciliation (active vs terminated)

`erp_employees` must mirror the approved directory. The daily `zkteco:sync-erp-master-data --force` (02:30)
keeps it in line; run it by hand when the Device User Sync page shows a different "in scope" number than HRM's
approved employees.

The summary line tells you everything:

```
Applied master sync: directory=738 sectors=… employees=956 warmed=… terminated=218
```

- `directory` — employees the HRM feed returned (`GET /api/v1/getemployeelisturl`). This is the truth.
- `employees` — local `erp_employees` rows (before the sweep trims the local mirror to the directory).
- `terminated` — rows marked terminated this run.

```bash
<PHP> artisan zkteco:sync-erp-master-data --pretend   # preview: writes nothing, shows what would terminate
<PHP> artisan zkteco:sync-erp-master-data --force     # apply
<PHP> artisan optimize:clear
```

The same reconciliation is on the Device User Sync page as **Sync ERP employees** (confirm-armed). It queues
`SyncErpMasterDataJob` and prints the outcome under the buttons on the next poll, so no shell is needed; both
paths write the same status record.

Read it this way:

| Output | Meaning |
|---|---|
| `directory=0` | The ERP call failed or `ERP_API_ENABLED=false` — nothing was changed. Fix connectivity first. |
| `directory=738 … terminated=218` | Correct: the local mirror held 218 employees the approved directory no longer lists. |
| `terminated=0` with `directory` equal to `employees` | Already in sync. |
| `terminated=0` with a much smaller `directory` | The shrink guard refused it (see below). |

The sweep only changes **status**. It never deletes from a terminal — after it, use **Purge inactive** on the
Device User Sync page (one device at a time; 218 deletes × 3 ZKTeco commands per device is a heavy single
request) and then **Verify roster** once the terminals poll.

## Face sync / nameless roster diagnostics

Two recurring complaints trace to different layers; run these read-only checks before touching anything.

**Roster rows show "— · PIN …" but the terminal's own employee list is correct.** The pane prints the
device-reported mirror name; Hikvision pushes leave that null until the `user_setup` ack lands or a
roster read-back reports it, so ~all rows can sit nameless while **Matched** stays green (matched = PIN is an
active ERP id). The pane now falls back to the ERP directory name badged **Directory name** — display only,
never "Name applied". Confirm the underlying mirror state:

```sql
SELECT employee_no, name, sent_name, name_confirmed_at, status, synced_at
FROM hikvision_device_users
WHERE device_id = 'GR9698577'
ORDER BY CAST(employee_no AS UNSIGNED);
-- Expect: name NULL on rows whose acks never landed; sent_name populated.

SELECT command_type, status, COUNT(*) FROM hikvision_device_commands
WHERE device_id = 'GR9698577' GROUP BY 1, 2;
```

**Verify/Rebuild roster does not backfill names.** Hikvision read-back paginates now (each reply chains the
next page, bounded by `hikvision.sync.user_search_max_pages`, default 50 pages' worth of rows), and Rebuild
supersedes any open search before starting fresh. If names still do not arrive after a Rebuild, the firmware
is not returning `name` in `UserInfo/Search` replies or not reporting `totalMatches` — check the diagnostics
page's command results for the `user_search` rows. Note: a complete sweep with a known total also sets
`observed_user_high_water`, so "roster not observed yet" clearing is a good completion signal.

**Faces do not reach same-model siblings.** Work the layers in order:

```sql
SELECT vendor, credential_type, COUNT(*) FROM device_user_templates GROUP BY 1, 2;
```

| Finding | Meaning | Action |
|---|---|---|
| No `hikvision/face` rows, diagnostics show `face-url-only` | Firmware returns `faceURL` links; this push-only app cannot download them | Enroll via operator webcam capture (Hikvision only); it stores a JPEG template that propagates same-model |
| No `zkteco/face` rows, log `ZKTeco: cdata biometric harvest outcome … reason=no-rows-served` | Firmware did not serve the `biophoto` table answer | Terminal-side limitation; a JPEG (`userpic`) cannot become a ZKTeco template. Document per device; faces must be enrolled per terminal |
| Templates exist, users present on sibling, faces still missing | Incremental sync used to skip present users | Fixed: incremental runs are credential-aware and re-queue a held user whose current face was never acked. Just re-run **Sync selected devices** |
| `propagate()` reasons `no-same-model-peer` / panel `model-unknown` | Sibling model blank or not approved, or different sector | Register the terminal model from the page (model matching is case/whitespace-insensitive now) and approve the sibling — an ops decision, not a code change |

**Hardware pilot (run once per vendor path before trusting fleet-wide):** enroll one test employee's face on a
source terminal → **Harvest biometrics** (or webcam capture for Hikvision) → confirm a `device_user_templates`
row → **Sync selected devices** (incremental, sibling selected) → confirm the face matches/unlocks on the
sibling terminal and the roster pane shows the user. An ack is not proof the face matches — only the terminal
test is.

After a deploy that changes config: rebuild the config cache (`php artisan config:cache`) or new keys such as
`hikvision.sync.user_search_max_pages` silently fall back to their code defaults.

Guard: a truncated ERP response cannot wipe the roster. The `directory` is compared with the previous
successful read (`erp.directory.last_count`, 90-day cache) and refused below
`ERP_PRUNE_MISSING_MIN_RATIO` (0.8). A genuine mass layoff should arrive through the HRM lifecycle events; if it
must come from the feed, lower the ratio for one run in `.env`.

## Scheduler

Plesk → Domains → `attendance.ciphercall.dev` → **Scheduled Tasks**, one task, every minute:

```
<PHP> <APP>/artisan schedule:run >> /dev/null 2>&1
```

The Laravel Toolkit's own **Scheduled Tasks** page must stay **disabled**: its extension
(`laravel-integration`) cannot be updated while the Plesk license is in grace period. If it is ever enabled,
delete the Plesk `schedule:run` task first — two schedulers run every repair, pull and prune twice.

Verify the device-user-change retry is registered after a deploy:

```bash
<PHP> artisan schedule:list | grep devices:retry-user-changes
```

That task replays employee approve/terminate changes that hit an offline device
(see [`EMPLOYEE_DEVICE_LIFECYCLE.md`](./EMPLOYEE_DEVICE_LIFECYCLE.md)); it is gated on
`DEVICE_CHANGE_RETRY_ENABLED`, which defaults to `true`.

The nightly roster convergence job is registered the same way:

```bash
<PHP> artisan schedule:list | grep devices:nightly-sync
```

Expect `0 0 * * *`. It refreshes the approved HRM directory and then queues every active
employee onto every approved device
(see [`EMPLOYEE_DEVICE_LIFECYCLE.md`](./EMPLOYEE_DEVICE_LIFECYCLE.md#nightly-reconciliation-safety-net)).
It rides the existing every-minute `schedule:run` Plesk task — **no extra Plesk scheduled
task is needed**. Gate: `DEVICE_NIGHTLY_SYNC_ENABLED` (default `true`); time:
`DEVICE_NIGHTLY_SYNC_SCHEDULE` (default `00:00`).

## Queue worker

A worker is required for the app's two queue jobs: `MirrorMobileDayToHrm` (mobile days going to HRM) and
`SyncDeviceUsersJob` (Device User Sync runs). Without one they sit in `jobs` and nothing retries the mirror.

Option 1 — Laravel Toolkit → **Queue** tab:

| Field | Value |
|---|---|
| Queue | `default` |
| Timeout | 1800 |
| Max Jobs | 0 |
| Max Time | 3600 |
| Stop Worker When Empty | unchecked |

One setting pairs with the worker's Timeout: the `database` connection's `retry_after` in `config/queue.php` defaults to **1900** seconds (`DB_QUEUE_RETRY_AFTER`). It must stay above the job timeout (> 1800), otherwise the connection hands a still-running run to a second worker.

Option 2 — when the toolkit cannot start a worker, a Plesk scheduled task every minute:

```
<PHP> <APP>/artisan queue:work --stop-when-empty --tries=3 --timeout=900 >> <APP>/storage/logs/queue.log 2>&1
```

`--stop-when-empty` is correct for this cron form only: the task ends when the queue is empty and the next
minute starts a fresh worker. Never pin a connection argument (`queue:work database`, `queue:work redis`);
the worker must follow `config('queue.default')`, exactly like the app does.

## Queue failure: `RedisException Connection refused`

The signature — from the worker or from `queue:retry` — means the **effective** connection is `redis` while
this host's queue is `database`. Two causes, usually the first:

- `bootstrap/cache/config.php` was built before the `.env` change (stale config cache).
- `.env` itself still says `QUEUE_CONNECTION=redis`.

Fix, in this order:

1. `<PHP> artisan optimize:clear`
2. Confirm the effective connection prints `database` (see health checks).
3. Restart the worker (Laravel Toolkit: toggle it off and on) so it re-reads config.
4. **Retry** the failed jobs in the toolkit's failed-jobs list, not **Delete** — the work never ran.

Never enable the scheduler while the queue is broken: the mirror and every Device User Sync run pile up in
`jobs` and nothing consumes them.

## Health checks

Run from `<APP>` as `<PHP> artisan <command>`:

| Check | How | Pass looks like |
|---|---|---|
| Effective queue connection | `artisan tinker --execute="echo config('queue.default');"` | prints `database` |
| Queue drains | `select count(*) from jobs` on the app database | falls to ~0 after a run |
| Scheduler registered | `artisan schedule:list` | expected entries, repair every 15 minutes |
| Scheduler executing | Plesk Scheduled Tasks list → last run | updates every minute (`schedule:list` proves registration only) |
| Migrations current | one punch on an enrolled Hikvision terminal | a day row in Attendance Requests |

## Commands used on this host

| Command | Answers |
|---|---|
| `artisan hikvision:doctor --device=<serial>` | Registry link, approval gate, roster, command outbox, last events, verdict and next action, plus the attendance day rows the mapped events produced. |
| `artisan attendance:repair-device-links --dry-run` | Hikvision terminals whose `hikvision_devices.attendance_device_id` no longer resolves; drop `--dry-run` to re-point them. |
| `artisan attendance:backfill-sectors --days=` | Rows whose `sector_id` still follows the device instead of the employee (`0` = every row). |
| `artisan attendance:mirror-mobile --days=` | Mobile days HRM has not mirrored yet; `--dry-run` lists them without queueing. |

## The mobile mirror is absent from `schedule:list` by design

`attendance:mirror-mobile` is registered only when `config('integration.service_token')` **and**
`config('integration.hrm_base_url')` are both non-empty (`routes/console.php`, lines 95-100). With an empty
`INTEGRATION_SERVICE_TOKEN` / `ERP_API_TOKEN` the entry is simply missing from `schedule:list`; that is the
gate, not a broken scheduler. `<PHP> artisan attendance:mirror-mobile --days=1 --dry-run` then prints
`HRM mirroring is not configured …` instead of listing days.

## Historical attendance recovery (HRM mirror backfill)

When old days show punches on attendance.ciphercall.dev but blank in HRM, the day rows exist here and were
never successfully pushed (`mirrored_at` null). Diagnose in this order — a broken queue blocks everything:

1. **Effective queue connection:** `artisan tinker --execute="echo config('queue.default');"` must print
   `database`. `redis`/refused ⇒ `optimize:clear`, fix `QUEUE_CONNECTION`, re-check, restart the worker.
   Never enable the scheduler while the queue is broken.
2. **Worker running:** Toolkit Queue tab (timeout 1800) or the 1-minute `queue:work --stop-when-empty`
   cron. `select count(*) from jobs` must drain to ~0.
3. **Scheduler:** `artisan schedule:list` shows `attendance:mirror-mobile --days=30`; Plesk `schedule:run`
   last run ≤ 1 min ago. Also confirm `INTEGRATION_HRM_BASE_URL` and `INTEGRATION_SERVICE_TOKEN` match HRM.
4. **Backlog evidence before touching anything:** counts of `jobs`/`failed_jobs`, failed payloads for
   `MirrorMobileDayToHrm`. **Retry, never Delete** failed jobs.
5. **Audit, then backfill in slices:**
   `artisan attendance:mirror-mobile --all --dry-run` (the recoverable list), then
   `--days=30` → `--days=90` → `--all` (off-hours), watching `jobs` drain between slices.
   HRM intake is idempotent; success stamps `mirrored_at`.
6. **Missing day rows** (inside 90 days only): `artisan zkteco:repair-attendance-requests --from=<d1> --to=<d2>
   --skip-master-sync --skip-enrich --no-clamp-receive-time --pretend`, then `--force`, then re-run the sweep
   (`--all` for anything older than 30 days). Access events prune at 90 days; day rows are never pruned.
7. **HRM decided rows:** a day whose HRM request row is already approved/rejected is never rewritten by a
   re-push. Check before assuming recovery failed; handling is an audited manual reset or a reconciliation
   command — never auto-approve.

Weekly guard: `attendance:mirror-mobile --all --dry-run` + `jobs` count + effective-connection check.
