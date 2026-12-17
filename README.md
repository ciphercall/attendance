# Attendance Automation

A self-hosted attendance automation platform for biometric terminals and a
mobile workforce. One Laravel monolith ingests punches from **ZKTeco ADMS**
(`/iclock/*`) and **Hikvision PushSDK** (`/iot/*`) terminals, reconciles them
into attendance days, and exposes a Blade + Livewire admin console, a reporting
suite, and a JSON API for an Android app and cross-domain integrators.

```
ZKTeco ADMS ─┐
Hikvision ───┼─► /iclock/*  /iot/*          (protocol endpoints, public)
Android app ─┼─► /api/v1/*                  (JWT for the app, public for the
HRM / SCM ───┘                              cross-domain integration surface)
                        │
                        ▼
        Attendance Automation (Laravel 13 + Livewire)
        Postgres 17 (attendance days, device telemetry, masters)
        Redis (cache + sessions)  ·  database queue (jobs)
                        │
                        ▼
        web console ── /login · dashboard · reports · admin · settings
```

## Repository layout

| Path | Contents |
|---|---|
| [`backend/`](backend/README.md) | the Laravel application (Blade + Livewire, API, console commands, migrations, seeders, docs) |
| [`deploy/`](deploy/README.md) | the container deployment: multi-stage Dockerfile, nginx/php-fpm config, compose stack (`api`, `queue`, `scheduler`, `web`, `redis`), fleet override, env template |

## What it does

- **Device ingestion.** ZKTeco ADMS (`/iclock/*`: ping, getrequest, cdata,
  rtlog, tabledata) and Hikvision PushSDK/OTAP (`/iot/*`, `/hikvision/*`) push
  into one normaliser. Raw payloads are retained, trimmed and pruned on a
  schedule; attendance repair runs before anything is deleted.
- **Attendance.** Direction-aware in/out pairing with a minimum gap and a
  future-clock clamp, day-shift handling, supervisor and HR approval flows, and
  an automatic repair sweep for missing punches (including recovery from a
  PostgreSQL dump).
- **Employees and devices.** Approved-employee directory, per-employee
  per-device sync state, cross-device credential fan-out (PIN/card/password
  across vendors, biometrics within a vendor/model), retries for offline
  devices.
- **Mobile workforce.** Attendance requests, GPS geo-tracking and trails, FCM
  wake, and Farm / Dealer / Market field-visit collection with photo uploads.
- **Reports.** Attendance, Android analytics, geo, and marketing field reports,
  with a shared A4 print format (letterhead, applied filters, audit footer,
  signature blocks) that prints or saves to PDF from the browser.
- **Access control.** Spatie roles and permissions on both the `web` and `api`
  guards, with a super-admin override and sector-scoped data.

## Quick start (local)

```bash
cd backend
cp .env.example .env          # APP_KEY, JWT_SECRET, Postgres + Redis
composer install
npm ci && npm run build
php artisan migrate --seed
php artisan serve             # http://127.0.0.1:8111
```

The maintenance work (retention prune, attendance repair, device retries, event
pulls, punch mirroring) is scheduled; run it with:

```bash
php artisan schedule:work     # + php artisan queue:work
```

The seeded admin is `superadmin@gmail.com` / `ts@87654321`. It is a documented
seed value, not a secret: change it on first login anywhere other than your own
machine.

## Deploy (containers)

```bash
docker compose -f deploy/docker-compose.yml -f deploy/docker-compose.fleet.yml \
  --env-file deploy/.env -p attendance up -d
```

- `api` (php-fpm 8.3), `queue` (`queue:work`), `scheduler` (`schedule:work`),
  `web` (nginx, published on `127.0.0.1:${WEB_PORT:-8111}`), and a stack-local
  `redis`.
- No database container: the deployment provides Postgres 17 and injects
  `DB_*`. See [`deploy/README.md`](deploy/README.md) for the environment
  contract, migrations, health checks and the known risks.
- Health: `GET /api/health` → `200 {"ok":true}` (unauthenticated, no DB touch);
  nginx also answers `GET /healthz`.

## Environment

All configuration is environment variables — no secrets in the repository.

| Group | Keys |
|---|---|
| App | `APP_NAME`, `APP_ENV`, `APP_DEBUG`, `APP_URL`, `APP_KEY`, `APP_TIMEZONE`, `JWT_SECRET` |
| Database | `DB_CONNECTION` (`pgsql`), `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` |
| Cache / session | `CACHE_STORE`, `SESSION_DRIVER`, `SESSION_SECURE_COOKIE`, `REDIS_HOST`, `REDIS_PORT` |
| Queue | `QUEUE_CONNECTION` (`database`), `DB_QUEUE_RETRY_AFTER` |
| Integrations | `ERP_API_*`, `SALES_API_*`, `INTEGRATION_*`, `CORS_ALLOWED_ORIGINS` (all disabled/blank by default) |
| ZKTeco | `ZKTECO_*` (retention, repair, polling windows) |
| Hikvision | `HIKVISION_PUSH_*`, `HIKVISION_RAW_LOG_*` |
| Maps / mobile | `GOOGLE_MAPS_API_KEY`, `FIREBASE_*` (blank = off) |

`backend/.env.example` documents the local set; `deploy/.env.example` is the
complete deployment template and the file the fleet provisioner renders into
`deploy/.env`.

## Documentation

- Application: [`backend/README.md`](backend/README.md) and the module docs in
  [`backend/docs/`](backend/docs)
- Deployment: [`deploy/README.md`](deploy/README.md)
- Device protocols: [`backend/docs/ZKTECO_ACCESS_CONTROL.md`](backend/docs/ZKTECO_ACCESS_CONTROL.md),
  [`backend/docs/HIKVISION_PUSH_SDK.md`](backend/docs/HIKVISION_PUSH_SDK.md),
  [`backend/docs/DEVICE_USER_SYNC.md`](backend/docs/DEVICE_USER_SYNC.md)
- Data lifecycle and retention: [`backend/docs/DATA_LIFECYCLE.md`](backend/docs/DATA_LIFECYCLE.md)
- Integration API: [`backend/docs/INTEGRATION_API.md`](backend/docs/INTEGRATION_API.md)

## License

Proprietary — all rights reserved.
