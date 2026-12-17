# Deployment and Operations

Deployment is handled by the fleet deploy layer in
[`../../deploy/`](../../deploy/README.md): a multi-stage Dockerfile
(`app` = php-fpm 8.3, `web` = nginx), a compose stack (`api`, `queue`,
`scheduler`, `web`, plus a stack-local `redis`), and a fleet override with
resource/log caps and image pins. This document covers the application side of a
deployment: the checks to run after one, and the device-facing configuration.

```
Cloudflare tunnel → fleet gatekeeper :8010 → 127.0.0.1:8111 (web, nginx, :80)
                                                     │ fastcgi
                                                     ▼
                                              api (php-fpm :9000)
                                                     ├─ queue     (queue:work)
                                                     ├─ scheduler (schedule:work)
                                                     └─ redis     (stack-local)
   api / queue / scheduler → fleet-postgres17:5432 on the external network `fleet-net`
```

## Hikvision PushSDK device access

Hikvision terminals connect outbound to the same host/port the ZKTeco devices
use, under `/iot/{DEVID}/...`. Open the app port to the device VLAN (or publish
it through the reverse proxy) and set:

```
HIKVISION_PUSH_ENABLED=true
HIKVISION_PUSH_USERNAME=admin
# Optional override; leave empty to use the commissioning default in config/hikvision.php.
HIKVISION_PUSH_PASSWORD=
# Must be true for HIKVISION_PUSH_PASSWORD to override the code default.
HIKVISION_PUSH_ALLOW_ENV_OVERRIDE=false
HIKVISION_PUSH_PREFIX=iot
HIKVISION_PUSH_ALLOWED_IPS=            # optional comma-separated CIDRs
HIKVISION_RAW_LOG_RETENTION_DAYS=30
```

Hikvision reuses the same public URL as ZKTeco ADMS, so no second tunnel or DNS
record is needed:

| PushSDK field | Value |
|---|---|
| Server IP Address | `attendance.ciphercall.dev` (or your own `APP_URL` host) |
| Port | `443` |
| Protocol | HTTPS |
| WebSockets Port | `443` |
| User Name | `admin` (or `HIKVISION_PUSH_USERNAME`) |
| Password | `php artisan hikvision:push-key --show` (or `HIKVISION_PUSH_PASSWORD` when overridden) |
| Path | `/iot/{DEVID}/global/0-global/model/service/operate/PUSH/*` |

There is no Device ID field on the PushSDK tab; the terminal sends its serial
automatically.

No new `.env` value is required for the key to work: when
`HIKVISION_PUSH_PASSWORD` is empty, the commissioning default in
`config/hikvision.php` is used. Retrieve the effective key with:

```bash
docker compose -f deploy/docker-compose.yml --env-file deploy/.env -p attendance \
  exec -T api php artisan hikvision:push-key --show
```

The commissioning default is a value committed to this repository, so treat it as
a known-tested convenience rather than a secret: set `HIKVISION_PUSH_PASSWORD`
plus `HIKVISION_PUSH_ALLOW_ENV_OVERRIDE=true` on any deployment that has real
terminals attached, and enter the same value on the terminal.

Verify the ingress with:

```bash
curl -s https://attendance.ciphercall.dev/iot/health
```

Configure the device at **System Maintenance → System Management → Network →
Device Access → PushSDK** and confirm Registration Status = Online. Full
protocol, hostname fallback and troubleshooting:
[`HIKVISION_PUSH_SDK.md`](HIKVISION_PUSH_SDK.md).

## Runtime URLs (local stack)

- App: `http://127.0.0.1:8111`
- Login page: `http://127.0.0.1:8111/login`
- Fleet health probe: `http://127.0.0.1:8111/api/health` → `{"ok":true}`

## Verification checklist

1. `npm run build` completes successfully (the image build runs it in the
   `assets` stage).
2. `php artisan livewire:publish --assets` has run (or
   `public/vendor/livewire/manifest.json` exists — the app entrypoint publishes
   on boot).
3. `php artisan migrate --force` and `php artisan db:seed --force` succeed.
4. `http://127.0.0.1:8111/login` returns 200.
5. `http://127.0.0.1:8111/api/health` returns 200 with `{"ok":true}`.
6. `http://127.0.0.1:8111/vendor/livewire/livewire.min.js` returns 200
   (Alpine/Livewire interactivity depends on this).
7. Sign in with the seeded admin (`superadmin@gmail.com` / `ts@87654321` — rotate
   the password immediately on a reachable host) and open **Overview → ZKTeco
   ADMS**.
8. Verify the horizontal ZKTeco page tabs (`Dashboard`, `Register Users`) render
   and switch correctly.
9. On the dashboard, verify stat cards + events/users/raw-logs tabs load and
   refresh.
10. On the register page, complete step 1 (enrollment) and confirm the step-2
    command progress updates.
11. `php artisan test` passes.
12. iClock smoke: `GET /iclock/cdata?SN=TEST&options=all` returns `registry=ok`.
13. `GET /api/v1/get-my-info` returns permissions when called with a JWT.
14. `php artisan zkteco:ui-health --user=superadmin@gmail.com` reports every
    sidebar route as `PASS` (200).
15. Open the app in both light and dark mode (topbar theme switch) and confirm
    the sidebar, tables, modals, drawers, and maps render without console errors.

## UI health check

The redesigned navigation is rendered on every authenticated page, so a single
broken nav entry or an unavailable cache/schema must never take the whole app
down. Run the health gate inside the `api` container after every deploy:

```bash
docker compose -f deploy/docker-compose.yml --env-file deploy/.env -p attendance \
  exec -T api php artisan zkteco:ui-health --user=superadmin@gmail.com
```

It authenticates the given account, renders every leaf in
`config/navigation` (plus grid/print routes with `--include-extra`), prints a
route/status/timing table, and exits non-zero on any non-2xx response. The
design-system reference lives in [`UI_KIT.md`](UI_KIT.md).

## Required database env vars

The database is provided by the deployment; the image ships no database server.

- `DB_CONNECTION=pgsql`
- `DB_HOST` (the shared Postgres 17 host, e.g. `fleet-postgres17`)
- `DB_PORT=5432`
- `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD`
- `DB_SSLMODE=prefer` (optional)

Cache and sessions use `REDIS_HOST`/`REDIS_PORT` (`redis:6379` on the stack's
internal network); the queue uses the Postgres `jobs` table
(`QUEUE_CONNECTION=database`, `DB_QUEUE_RETRY_AFTER=1900`).

## Performance baseline config

- php-fpm dynamic pool in [`../../deploy/php-fpm.conf`](../../deploy/php-fpm.conf)
- opcache enabled in [`../../deploy/php.ini`](../../deploy/php.ini)
- nginx static compression + cache headers in
  [`../../deploy/nginx.conf`](../../deploy/nginx.conf)
- nginx `^~ /livewire` and `^~ /livewire-` prefix locations route Livewire JS
  and update endpoints to Laravel (required for sidebar and dropdown
  interactivity)
- nginx `^~ /iclock` and `^~ /iot/` keep device traffic unbuffered and
  uncompressed — never change those blocks
- `queue` and `scheduler` services run in the same stack; the scheduler is
  started by default because retention, repair and device-retry work is all
  scheduled
- the image never runs `config:cache` / `route:cache` (closure routes cannot be
  route-cached, and the app reads a few values through `env()` at runtime)
