# Attendance Automation — fleet deployment package

Production-style container build for the Attendance Automation Laravel 13 +
Livewire monolith, wired for the on-demand fleet (`on-demand-gatekeeper`) as the
project `attendance` (public host `https://attendance.ciphercall.dev`, internal
port `8111`).

```
Cloudflare tunnel → fleet gatekeeper :8010 → 127.0.0.1:8111 (web, nginx, :80)
                                                     │ fastcgi
                                                     ▼
                                              api (php-fpm :9000)
                                                     ├─ queue      (queue:work)
                                                     ├─ scheduler  (schedule:work)
                                                     └─ redis      (stack-local, internal)
  api / queue / scheduler → fleet-postgres17:5432 on the external network `fleet-net`
```

Everything in this directory is additive: no application file is modified by the
deployment package (the one application change it depends on is the
unauthenticated `GET /api/health` route in `backend/routes/api.php`).

| File | Purpose |
|---|---|
| `Dockerfile` | multi-stage build: `assets` (npm ci + vite build), `vendor` (composer, no dev), `app` (php-fpm 8.3), `web` (nginx) |
| `nginx.conf` | nginx edge: serves `public/`, forwards PHP to `api:9000`, preserves `/iclock/*` + `/iot/*` verbatim, rebuilds Host/scheme for Laravel |
| `php.ini` | production PHP settings (opcache, uploads, memory) |
| `php-fpm.conf` | FPM pool sized for the 1536 MB / 1.5 CPU cap of `api` |
| `docker-entrypoint.sh` | fails fast on `APP_KEY`/`JWT_SECRET`, waits for Postgres, waits for the `jobs` table, prepares caches; shared by api/queue/scheduler |
| `docker-compose.yml` | base stack: `api`, `queue`, `scheduler`, `web`, `redis`. **No database container** |
| `docker-compose.fleet.yml` | fleet override: pinned image tags, `fleet.managed`/`fleet.slug` labels, mem/cpu/pid/log caps |
| `.env.example` | template the provisioner renders into `.env` |
| `../.dockerignore` | build-context excludes (repo root) |

---

## 1. What the fleet needs from this package

> **Before enabling:** these files must be committed to the branch the fleet
> deploys (`main`) and pushed. The provisioner runs `git reset --hard
> origin/main` **and `git clean -fd`**, which deletes untracked files — an
> uncommitted `deploy/` would disappear from the VPS checkout.

| Registry field | Value |
|---|---|
| `slug` | `attendance` |
| `hostnames` | `["attendance.ciphercall.dev"]` |
| `compose.cwd` | `deploy` |
| `compose.file` | `deploy/docker-compose.yml` |
| `compose.envFile` | `deploy/.env` (rendered from `.env.example`) |
| `compose.fleetOverride` | `deploy/docker-compose.fleet.yml` |
| `compose.projectName` | `attendance` |
| `compose.service` | `api` (php-fpm — this is what `exec -T api` hits) |
| `routes[0].upstreamPort` | `8111` (published by `web` on `127.0.0.1` only) |
| `build.images` | `attendance/app` **and** `attendance/web` |
| `env.template` | `deploy/.env.example` |
| `env.generated` | `["APP_KEY", "JWT_SECRET"]` |
| `database.mode` | `shared` |
| `database.engine` | `postgres17` (`fleet-postgres17`, host port `5432`) |
| `database.name` / `database.user` | `attendance` / `attendance` |
| `database.migrate` | `php artisan migrate --force` |
| `database.seed` | `php artisan db:seed --force` (`seedMode: if-empty`) |
| health | **`http://127.0.0.1:8111/api/health` → 200** (`{"ok":true}`) |
| `resources` | `memoryMb: 2688`, `cpus: 3.0` (sum of the per-service caps below) |

**Build context:** the compose files live in `deploy/`, so the build context is
`..` (the repository root) and the Dockerfile path is `deploy/Dockerfile`.

### Services and caps

| Service | Image | Command | Caps | Port |
|---|---|---|---|---|
| `api` | `attendance/app` | `php-fpm -F` | 1536m / 1.5 / 256 pids | `9000` (internal) |
| `queue` | `attendance/app` | `php artisan queue:work --sleep=3 --tries=1 --timeout=1800` | 384m / 0.5 / 256 pids | — |
| `scheduler` | `attendance/app` | `php artisan schedule:work` | 384m / 0.5 / 128 pids | — |
| `web` | `attendance/web` | `nginx -g 'daemon off;'` | 256m / 0.5 / 128 pids | `127.0.0.1:${WEB_PORT:-8111}:80` |
| `redis` | `redis:7-alpine` | `redis-server --appendonly yes` | 128m / 0.2 / 64 pids | none (internal only) |

Every service joins the external network `fleet-net` and carries json-file log
caps (`max-size 10m`, `max-file 3`).

---

## 2. Build

The build context is the **repository root**, so both compose files live in
`deploy/` and use `context: ..`.

```bash
# from the repository root (attendance/)
export FLEET_IMAGE_TAG="$(git rev-parse --short HEAD)"

docker compose \
  -f deploy/docker-compose.yml \
  -f deploy/docker-compose.fleet.yml \
  --env-file deploy/.env \
  -p attendance \
  build
```

* `web` is a second stage/target of the same Dockerfile and is tagged
  `attendance/web:<tag>`; `api`, `queue` and `scheduler` all use
  `attendance/app:<tag>`.
* Build arguments: `GIT_SHA` (baked into `.attendance-image-sha` + the OCI
  label). The provisioner exports `FLEET_IMAGE_TAG`; the compose default
  `GIT_SHA=unknown` applies unless it also passes `GIT_SHA`.
* The `assets` stage runs `npm ci` + `vite build`. `vite.config.js` uses
  `laravel-vite-plugin`'s `bunny()` font helper, which downloads its woff2 files
  during the build — the build needs egress.
* PHP extensions installed in `app`: `pdo_pgsql`, `zip`, `intl`, `gd`,
  `opcache`, `pcntl`, `posix`, `redis` (pecl). `postgresql-client` is included
  for the operator dump-recovery command.
* Expected build time: 3–6 min on the Contabo VPS (fleet cap is 15 min).

## 3. Run

```bash
docker compose \
  -f deploy/docker-compose.yml \
  -f deploy/docker-compose.fleet.yml \
  --env-file deploy/.env \
  -p attendance \
  up -d --force-recreate
```

The external network, the shared `fleet-postgres17` and the `attendance`
database/role must already exist (the provisioner creates them).

Stop (keeps `attendance-storage` and `attendance-redis`):

```bash
docker compose ... -p attendance down
```

## 4. Health checks

```bash
# the fleet readiness probe — unauthenticated, no DB touch
curl -sS http://127.0.0.1:8111/api/health          # -> {"ok":true}

# nginx-only liveness (used by the compose healthcheck of `web`)
curl -sS http://127.0.0.1:8111/healthz

# the sign-in screen (proves PHP-FPM + sessions/redis)
curl -sS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8111/login

# PHP + Postgres + Redis, i.e. "would an operator's first click work" (302 → /login)
curl -sS -o /dev/null -w '%{http_code} %{redirect_url}\n' http://127.0.0.1:8111/
```

`api`'s own compose healthcheck is a real php-fpm probe
(`fsockopen('127.0.0.1', 9000)`) — the previous package's
`php -r "echo 'ok';"` reported healthy with a dead pool.

Public URL once the fleet route is enabled:
`https://attendance.ciphercall.dev/api/health`.

## 5. Migrations and seed data

The fleet runs these through the running `api` container (900 s timeout per
step, with retries):

```bash
docker compose -f deploy/docker-compose.yml -f deploy/docker-compose.fleet.yml \
  --env-file deploy/.env -p attendance \
  exec -T api php artisan migrate --force

docker compose ... exec -T api php artisan db:seed --force
```

* **59 migration files** in `database/migrations` (schema, cache, jobs,
  ZKTeco/Hikvision tables, ERP/marketing mirrors, push-password data
  migrations). No schema or table names were renamed during the
  generalisation sweep.
* `DatabaseSeeder` runs 5 seeders: `PermissionSeeder`, `DeviceModelSeeder`,
  `MobileAppEndpointConfigSeeder`, `MarketingCompanySeeder` (93 curated
  companies from `database/seeders/data/marketing_companies.json`) and the
  super-admin account. It is idempotent (`updateOrCreate` + upsert-style
  seeders), so a re-run is safe, but `seedMode: if-empty` keeps it to one run.
* `MobileAppEndpointConfigSeeder` reads `env('ERP_API_BASE_URL')` and
  `env('APP_URL')` at seed time to build the `base.hrm` / `base.zkteco` rows, so
  the shell that runs `db:seed` must see the same env the container has
  (`docker compose exec` inherits it).

## 6. Required environment

Rendered into `deploy/.env` from `.env.example`. The fleet overwrites the marked
keys.

| Key | Source | Notes |
|---|---|---|
| `APP_KEY` | **fleet-generated** | `base64:<32 bytes>`; the entrypoint normalises anything else |
| `JWT_SECRET` | **fleet-generated** | 64 hex chars; required — an empty value breaks every `/api/v1/login`. The entrypoint refuses to boot |
| `APP_URL` | fleet | `https://attendance.ciphercall.dev` |
| `DB_CONNECTION` `DB_HOST` `DB_PORT` `DB_DATABASE` `DB_USERNAME` `DB_PASSWORD` `DATABASE_URL` | **fleet** | `pgsql` / `fleet-postgres17` / `5432` / `attendance` / `attendance` / secret |
| `CACHE_STORE`, `SESSION_DRIVER` | template | `redis` (the stack-local `redis` service) |
| `REDIS_HOST`, `REDIS_PORT` | template | `redis` / `6379`; `REDIS_PASSWORD=null` (no auth, no published port) |
| `QUEUE_CONNECTION` | template | `database` — see §7 risk 3 |
| `DB_QUEUE_RETRY_AFTER` | template | `1900`, above the worker's `--timeout=1800` |
| `LOG_CHANNEL` | compose | `stderr` (the json-file driver is capped) |
| `MAIL_MAILER` | compose | `log` — mail goes to the container log, never sent |
| `ERP_API_ENABLED`, `SALES_API_ENABLED`, `ERP_AUTH_BRIDGE_ENABLED`, `ERP_MASTER_SYNC_ENABLED` | compose | `false` — no outbound integration calls |
| `ERP_API_TOKEN`, `INTEGRATION_SERVICE_TOKEN` | template | empty |
| `RUN_MIGRATIONS` | compose | `false` — the fleet owns migrate/seed |
| `WEB_PORT` | fleet (`routes[0].upstreamPort`) | `8111`, published on `127.0.0.1` only |
| `FLEET_IMAGE_TAG` | fleet | image tag = git sha |
| `HIKVISION_PUSH_PASSWORD` | template | empty = commissioning default in `config/hikvision.php` (see §7 risk 2) |

Compose pins the non-negotiables: `APP_ENV=production`, `APP_DEBUG=false`,
`LOG_CHANNEL=stderr`, `DB_CONNECTION=pgsql`, `REDIS_HOST=redis`,
`MAIL_MAILER=log`, the four integration flags, `RUN_MIGRATIONS=false`, and
`QUEUE_CONNECTION=database` on the worker.

## 7. Known risks and open items

1. **`APP_KEY` format.** The fleet writes `base64:<32 bytes>` correctly. A
   hand-filled `.env` with a 64-char hex or a passphrase is accepted by the
   entrypoint, which derives a stable `base64:sha256(value)` key (deterministic,
   so sessions survive container recreation). `docker compose exec` bypasses the
   entrypoint and sees the raw value — irrelevant for `migrate`/`db:seed`.
2. **Hikvision commissioning key is a committed default.** `config/hikvision.php`
   (and two data migrations + the diagnostics panel copy) hold the default
   PushSDK key. It was renamed during the de-branding sweep, but it is still a
   value in the repository: set `HIKVISION_PUSH_PASSWORD` +
   `HIKVISION_PUSH_ALLOW_ENV_OVERRIDE=true` and enter the same value on the
   terminal before attaching a real device.
3. **The queue runs on the database driver, not Redis.** `config/queue.php`
   sets the database `retry_after` to 1900s because it must stay above
   `SyncDeviceUsersJob::$timeout` (1800s). The worker therefore runs with
   `--timeout=1800`, and the redis connection (default `retry_after` 1800)
   would sit exactly on that boundary. Redis still backs cache and sessions.
4. **No image runs `config:cache` / `route:cache`.** `routes/web.php` and
   `routes/api.php` register closures that `route:cache` refuses to serialise,
   and a few operator paths read `env()` at runtime. The entrypoint does
   `package:discover`, `storage:link`, `livewire:publish` (when needed) and
   `view:cache` only.
5. **Seeded super-admin.** `DatabaseSeeder` creates
   `superadmin@gmail.com` / `ts@87654321` (both generic — no company token, so
   they were left untouched). That password is in the repository: rotate it
   through *User & Admin → Users* right after the first sign-in on any
   reachable host, e.g.

   ```bash
   docker compose ... -p attendance exec -T api php artisan tinker --execute="\
   \App\Models\User::where('email','superadmin@gmail.com')->first()->update(['password'=>bcrypt('CHANGE-ME')]);"
   ```
6. **Device ingress is unauthenticated by protocol.** `/iclock/*` accepts
   ZKTeco ADMS pushes with no token (that is the ADMS protocol posture, kept
   deliberately), and `/iot/*`, `/hikvision/*` authenticate the terminal with
   the PushSDK key. A public host therefore accepts device traffic from anyone
   who knows the URL; do not register real terminals against a shared demo.
7. **The scheduler really runs.** It schedules raw-log cleanup (hourly), data
   pruning, Hikvision command reconciliation and event pulls, the
   ZKTeco/Hikvision attendance repair sweeps, the offline-device retry and the
   mobile-punch mirror. With no terminals provisioned and no integration token
   configured the mirror and pulls are no-ops that log a warning. That is
   expected, but the log will contain those warnings.
8. **`plesk/ext-laravel-integration`** is in `composer.lock` and installs into
   the image. It registers one console service provider and is inert outside
   Plesk; no application code references it. It can be dropped from
   `composer.json` on a later dependency refresh.
9. **Storage volume.** `attendance-storage` holds `storage/app/public`
   (uploaded marketing photos), cached Blade views and the framework
   directories; the image entrypoint recreates the directory layout on boot
   because an empty volume hides it. `web` mounts it read-only so nginx can
   serve `/storage/*` through the `public/storage` symlink baked into the image.
   `attendance-redis` keeps cache/session data with AOF.
10. **`GIT_SHA` build-arg.** The provisioner exports `FLEET_IMAGE_TAG` but not
    necessarily `GIT_SHA`; the compose default `unknown` is then baked into
    `.attendance-image-sha`. The image tag still carries the sha.
11. **Janitor image list.** `build.images` must list both `attendance/app` and
    `attendance/web` or the `web` tags will never be garbage-collected.
12. **`storage/logs`.** `LOG_CHANNEL=stderr` means Laravel writes nothing to
    `storage/logs`; anything an operator tool writes there lives in the volume
    and is lost on `compose down -v`.

## 8. Post-seed state

No production dump is loaded. A fresh seed gives:

* permissions, roles (`Super Admin` on both `web` and `api` guards) and the
  super-admin account described above;
* the device model catalogue and the mobile app endpoint configuration (its
  base URLs point at the fleet HRM host and this app's own `APP_URL`, but every
  integration flag is off);
* the 93-row curated company master.

Disabled by default:

* **Mail** — `MAIL_MAILER=log`, `MAIL_FROM_ADDRESS=attendance@example.invalid`.
* **Broadcast** — `BROADCAST_CONNECTION=log`.
* **ERP / HRM integration** — `ERP_API_ENABLED=false`, `ERP_AUTH_BRIDGE_ENABLED=false`,
  `ERP_MASTER_SYNC_ENABLED=false`, no token.
* **Sales integration** — `SALES_API_ENABLED=false`, no token.
* **Mobile-punch mirror** — `INTEGRATION_SERVICE_TOKEN` empty, so
  `attendance:mirror-mobile` warns and does nothing.
* **Cross-device fan-out** — `DEVICE_USER_SYNC_ENABLED=false`.
* **Maps / FCM** — `GOOGLE_MAPS_API_KEY` and the Firebase credentials blank.

## 9. Troubleshooting

| Symptom | Check |
|---|---|
| `up` fails with "network fleet-net not found" | `docker network create fleet-net` / start the shared DB stack |
| Container exits: `APP_KEY is required` / `JWT_SECRET is required` | render `deploy/.env` (provisioner) or set the value manually |
| 500 on every page, log says "Unsupported cipher or incorrect key length" | the entrypoint normalises it — check the log line about APP_KEY, then the key's length |
| 500 on login, `SQLSTATE[42P01] … sessions` | sessions use Redis; check `redis` is healthy and `REDIS_HOST=redis` resolves on `fleet-net` |
| 500 on `/api/v1/login`, `JWTException: Secret is not set` | `JWT_SECRET` is empty in `deploy/.env` |
| `502` from the fleet after ready | `docker compose logs web api`; `web` must resolve `api:9000` on `fleet-net` |
| Redirects to `http://127.0.0.1:8111/...` | nginx `X-Forwarded-Host`/`-Proto` rewrite missing — check the `web` logs and the proxy's headers |
| Queue worker restarts in a loop | the `jobs` table does not exist yet (migrations) — the entrypoint waits up to 5 min for it |
| Vite manifest missing (`Unable to locate file in Vite manifest`) | the `assets` stage failed (usually no egress for the bunny fonts, or `npm ci` out of sync); rebuild without cache |
| `attendance:mirror-mobile` warnings in the scheduler log | expected with no integration token (§7.7) |
| Devices not ingesting | check the terminal's Cloud Server Setting host/port/HTTPS, and that nginx still serves `^~ /iclock` unbuffered |

## 10. Deployment record

- Initial import: the app was de-branded (product name, report letterheads,
  seeded hosts/URLs, committed installer/doc credentials), the legacy local
  docker stack and Plesk-duplicated deploy files were removed, and this fleet
  package was added. Health is `GET /api/health` → `{"ok":true}`
  (`http://127.0.0.1:8111/api/health`), which the registry polls.
- Carried limitations: no device terminals are provisioned; scheduler warnings
  for the mirror/pull tasks are expected; `storage/` state lives in the
  `attendance-storage` volume, not the image.

## PCNS notifications (fleet)

PCNS runs **embedded** in this app: notifications are written to `pcns_notifications` / `pcns_events` in the app's own PostgreSQL database (migration `2026_12_28_000001_create_pcns_embedded_tables`). There is no separate hub service or subdomain. The fleet entry `attendance` sets `PCNS_ENABLED=true`, `PCNS_SANDBOX=false`, `PCNS_APP_CODE=attendance_demo`, `PCNS_FRONTEND_ORIGIN=https://attendance.ciphercall.dev` and the `REVERB_*` credentials for the embedded realtime service.

- Blade/Livewire pages read `config('pcns.enabled')` on the server, so no Vite flag is needed; the fleet env override enables the live inbox and demo CRUD fallback when disabled.
- Realtime: the `reverb` service (same `attendance/app` image, `php artisan reverb:start --host=0.0.0.0 --port=8080`, network alias `attendance-reverb` on `fleet-net`) is proxied through nginx `location /app/` on the same origin. The api container publishes `inbox.changed` to `PCNS_REVERB_INTERNAL_URL=http://attendance-reverb:8080`. Leave `REVERB_APP_ID`/`REVERB_APP_KEY`/`REVERB_APP_SECRET` empty to disable realtime — `/pcns/context` then reports `socket=false` and `resources/js/pcns.js` polls every 15 s.
- After the first deploy/warm, run `php artisan migrate --force` (adds the embedded tables) and optionally `php artisan pcns:demo-seed` inside the api container (`pcns:bootstrap`/`pcns:sync-registry`/`pcns:sync-catalog` are gone).
- The scheduler container runs `pcns:reminders` (every minute) and `pcns:scan` (every five minutes); there is no `pcns:dispatch`.
- Project runbook lives in the backend repo's `docs/PCNS_NOTIFICATION.md`.