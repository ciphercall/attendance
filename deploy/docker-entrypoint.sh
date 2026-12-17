#!/bin/sh
# =============================================================================
#  Attendance Automation — application image entrypoint
#
#  Shared by every service that runs this image:
#    api        php-fpm -F                  -> fail fast, wait for DB, serve
#    queue      php artisan queue:work ...   -> wait for DB + jobs table, work
#    scheduler  php artisan schedule:work    -> wait for DB, run the schedule
#
#  It never runs migrations or seeds: the fleet owns those steps
#  (php artisan migrate --force / db:seed --force) and RUN_MIGRATIONS=false.
#  Set RUN_MIGRATIONS=true only for a standalone/local stack.
# =============================================================================
set -eu

log() { printf 'attendance-entrypoint: %s\n' "$*" >&2; }

# -----------------------------------------------------------------------------
#  APP_KEY
#
#  Laravel needs exactly 32 bytes (or "base64:" + 32 bytes). The fleet
#  provisioner generates APP_KEY as base64 of 32 random bytes, but a manually
#  filled .env often holds a 64-char hex or an arbitrary passphrase, which
#  Laravel rejects with "Unsupported cipher or incorrect key length" (every page
#  then 500s inside EncryptCookies). Derive a stable, valid key from whatever
#  was injected; the derivation is deterministic so sessions/cookies survive
#  container recreation.
# -----------------------------------------------------------------------------
normalize_app_key() {
  php -r '
$key = getenv("APP_KEY");
if ($key === false || $key === "") {
    fwrite(STDERR, "APP_KEY is empty\n");
    exit(1);
}
if (strncmp($key, "base64:", 7) === 0) {
    $raw = base64_decode(substr($key, 7), true);
    if ($raw !== false && strlen($raw) === 32) {
        echo $key;
        exit(0);
    }
} elseif (strlen($key) === 32) {
    echo $key;
    exit(0);
}
echo "base64:" . base64_encode(hash("sha256", $key, true));
'
}

if [ -z "${APP_KEY:-}" ]; then
  log "APP_KEY is required (deploy/.env or the fleet-injected value)"
  exit 1
fi

if ! normalized_key="$(normalize_app_key)"; then
  log "APP_KEY could not be normalised - refusing to start"
  exit 1
fi
if [ "$normalized_key" != "$APP_KEY" ]; then
  log "APP_KEY is not a valid Laravel key; derived a stable base64 key from the injected value"
fi
APP_KEY="$normalized_key"
export APP_KEY

# JWT_SECRET signs the api guard's tokens (tymon/jwt-auth). An empty value makes
# /api/v1/login throw JWTException("Secret is not set"), so refuse to start
# instead of serving a broken mobile API.
if [ -z "${JWT_SECRET:-}" ]; then
  log "JWT_SECRET is required (deploy/.env or the fleet-injected value)"
  exit 1
fi

# -----------------------------------------------------------------------------
#  Storage layout
#
#  /var/www/html/storage is a shared named volume, so an empty volume can hide
#  the directories the image created. Recreate them (best effort: the volume is
#  owned by www-data, which is who we run as).
# -----------------------------------------------------------------------------
ensure_storage() {
  mkdir -p \
    storage/app/private \
    storage/app/public \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache 2>/dev/null || true
}

# -----------------------------------------------------------------------------
#  Database probes (plain PDO, no framework bootstrap needed)
# -----------------------------------------------------------------------------
db_ready() {
  php -r '
$driver = getenv("DB_CONNECTION") ?: "pgsql";
$host   = getenv("DB_HOST") ?: "fleet-postgres17";
$port   = getenv("DB_PORT") ?: "5432";
$name   = getenv("DB_DATABASE") ?: "";
$dsn    = $driver === "pgsql"
    ? "pgsql:host={$host};port={$port};dbname={$name};connect_timeout=3"
    : "mysql:host={$host};port={$port};dbname={$name}";
try {
    new PDO($dsn, (string) getenv("DB_USERNAME"), (string) getenv("DB_PASSWORD"), [PDO::ATTR_TIMEOUT => 3]);
    exit(0);
} catch (Throwable $e) {
    exit(1);
}
' 2>/dev/null
}

# table_ready <table>  — to_regclass() resolves through the connection's
# search_path, so this needs no schema name and no quoting.
table_ready() {
  ATTENDANCE_WAIT_TABLE="$1" php -r '
$table  = getenv("ATTENDANCE_WAIT_TABLE") ?: "jobs";
$host   = getenv("DB_HOST") ?: "fleet-postgres17";
$port   = getenv("DB_PORT") ?: "5432";
$name   = getenv("DB_DATABASE") ?: "";
$dsn    = "pgsql:host={$host};port={$port};dbname={$name};connect_timeout=3";
try {
    $pdo = new PDO($dsn, (string) getenv("DB_USERNAME"), (string) getenv("DB_PASSWORD"), [PDO::ATTR_TIMEOUT => 3]);
    $stmt = $pdo->prepare("SELECT to_regclass(?)");
    $stmt->execute([$table]);
    exit($stmt->fetchColumn() === null ? 1 : 0);
} catch (Throwable $e) {
    exit(1);
}
' 2>/dev/null
}

table_ready_jobs() {
  table_ready jobs
}

# wait_for <probe> <max-attempts> <label>
wait_for() {
  fn="$1"
  attempts="$2"
  label="$3"
  n=0
  while [ "$n" -lt "$attempts" ]; do
    if "$fn"; then
      if [ "$n" -gt 0 ]; then
        log "$label is ready (after $((n * 2))s)"
      fi
      return 0
    fi
    n=$((n + 1))
    if [ "$n" -eq 1 ] || [ $((n % 10)) -eq 0 ]; then
      log "waiting for $label (${n}/${attempts})"
    fi
    sleep 2
  done
  return 1
}

# -----------------------------------------------------------------------------
#  Laravel housekeeping
#
#  Deliberately NO `config:cache` / `route:cache`:
#    * routes/web.php and routes/api.php use closures, which `route:cache`
#      refuses to serialise;
#    * MobileAppEndpointConfigSeeder reads env() directly, and several operator
#      paths expect a live view of the environment.
#  `view:cache` only compiles Blade, which is safe and saves a first-hit cost.
# -----------------------------------------------------------------------------
prepare_application() {
  ensure_storage

  # bootstrap/cache/packages.php is not baked into the image (the build context
  # excludes it); regenerate it so the first request is not slower.
  php artisan package:discover --no-interaction >/dev/null 2>&1 \
    || log "package:discover failed - continuing"

  # public/storage -> storage/app/public (idempotent, best effort).
  php artisan storage:link --no-interaction >/dev/null 2>&1 || true

  # Livewire serves its JS from a published manifest on some versions.
  if [ ! -f public/vendor/livewire/manifest.json ]; then
    php artisan livewire:publish --assets --no-interaction >/dev/null 2>&1 || true
  fi

  php artisan view:cache --no-interaction >/dev/null 2>&1 || true
}

# -----------------------------------------------------------------------------
#  Role dispatch
# -----------------------------------------------------------------------------
case "${1:-}" in
  php-fpm*) role="fpm" ;;
  php)      role="cli" ;;
  *)        role="exec" ;;
esac

db_ok=1
if [ "$role" != "exec" ]; then
  if ! wait_for db_ready 60 "database ${DB_HOST:-fleet-postgres17}:${DB_PORT:-5432}/${DB_DATABASE:-?}"; then
    # Do not crash: keep the container up so logs and the fleet UI stay
    # observable. Login, sessions and migrations fail until the DB is reachable.
    log "database is not reachable yet - starting anyway"
    db_ok=0
  fi
fi

if [ "$db_ok" = "1" ] && [ "$role" = "cli" ] && [ "${2:-}" = "artisan" ] && [ "${3:-}" = "queue:work" ]; then
  # The fleet runs migrations after `up`, so the jobs table may not exist yet.
  # Wait for it instead of crash-looping the worker.
  if ! wait_for table_ready_jobs 150 "the queue table (jobs)"; then
    log "the jobs table is still missing - the worker will retry on restart"
  fi
fi

if [ "$db_ok" = "1" ] && [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
  log "RUN_MIGRATIONS=true - running php artisan migrate --force"
  php artisan migrate --force --no-interaction || log "migrate failed - continuing"
fi

if [ "$role" = "fpm" ]; then
  prepare_application
fi

if [ "$role" = "cli" ]; then
  ensure_storage
  php artisan package:discover --no-interaction >/dev/null 2>&1 || true
fi

if [ "$role" != "exec" ] && [ -n "${ATTENDANCE_PRINT_RUNTIME:-}" ]; then
  log "APP_ENV=${APP_ENV:-} APP_DEBUG=${APP_DEBUG:-} DB_HOST=${DB_HOST:-} REDIS_HOST=${REDIS_HOST:-} image=$(cat .attendance-image-sha 2>/dev/null || echo unknown)"
fi

exec "$@"
