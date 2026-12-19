# Employee lifecycle → devices (HRM ↔ device platform)

Two apps, one contract: `hrm` (HRM) owns the employee status; this app
(`attendance-automation`, served at `attendance.ciphercall.dev`) owns the ZKTeco and Hikvision
terminals. HRM never talks to a device, and a device never talks to HRM.

```
HRM approve/terminate
  └─ EmployeeDeviceSyncNotifier  → outbox row + POST (5 s timeout)
       └─ POST /api/v1/integration/employee-device-sync
            └─ DeviceUserChangeService::apply()
                 ├─ reachable device → vendor command queued, task = queued
                 └─ offline device   → task = pending (reason), retried by cron
       ← { devices: [...], summary: {...} }
  └─ API response gains `device_sync` → react-toastify toast in the SPA
```

## Who triggers it

| HRM action | Endpoint | Event | Device effect |
|---|---|---|---|
| Employee status → `approved` | `POST /api/v1/emp/status/update/{id}` | `approved` | Add to every approved device |
| Termination → `approved` | `POST /api/v1/trm/status/update/{id}` | `terminated` | Delete from every approved device |
| Employee delete | `DELETE /api/v1/employees/{id}` | `terminated` | Delete from every approved device |

Only a **status transition** fires an event: re-saving the same status sends nothing. Employees created as
`pending` are not synced — they reach the devices when they are approved.

## Request

`POST https://attendance.ciphercall.dev/api/v1/integration/employee-device-sync`
`Authorization: Bearer <INTEGRATION_SERVICE_TOKEN>` (same shared secret on both sides), `Accept: application/json`.

```json
{
  "event": "approved",
  "request_id": "8f14e45f-ceea-467f-a3d1-1c2c2c1b7f10",
  "occurred_at": "2026-11-29 10:00:00",
  "employee": {
    "id": 101,
    "emp_id": "emp-101",
    "pin": 101,
    "name": "Rahim Uddin"
  },
  "sector_id": 1
}
```

- `request_id` is the **idempotency key**. A redelivery returns the stored report and queues nothing.
- `pin` is the employee id — the terminals use it as the PIN/employeeNo.
- `sector_id` is informational; a device's own sector decides the ZKTeco roster row.

Validation errors → `422 {success: false, errors}`. Missing/wrong token → `401`.

## Response

```json
{
  "success": true,
  "request_id": "8f14e45f-...",
  "employee_id": 101,
  "action": "add",
  "devices": [
    {
      "device_id": 3,
      "device_name": "Hikvision GR9698632",
      "device_type": "hikvision",
      "status": "updated",
      "reason": null,
      "employees": 1
    },
    {
      "device_id": 1,
      "device_name": "VGU6251500098",
      "device_type": "zkteco",
      "status": "pending",
      "reason": "offline",
      "employees": 1
    }
  ],
  "summary": { "updated": 1, "pending": 1, "employees": 1, "tasks": 2 },
  "reason": null
}
```

`status`: `updated` (command queued for a reachable device), `pending` (device unreachable / not resolvable),
`partial` (bulk run that mixed both).

`reason` codes:

| Code | Meaning |
|---|---|
| `offline` | No contact inside the presence window (ZKTeco 2 min / Hikvision 10 min). Power cut, cable, network. |
| `not_linked` | Hikvision attendance device has no resolved PushSDK profile. |
| `missing_profile` | ZKTeco device row has no serial/identifier. |
| `unsupported` | Device type is not ZKTeco/Hikvision. |
| `queue_error` | The vendor command could not be written (DB error). |
| `no_devices` | No approved syncable device in scope. |
| `no_employees` / `invalid_employee` | Payload did not identify an employee. |
| `device_service_unreachable` / `device_service_rejected` / `disabled` | HRM-side delivery problems (returned by HRM's notifier, not this app). |

## Retries — two levels, never a resync

1. **HRM → this app** (event delivery). Every event is written to `employee_device_sync_events` before the
   POST. A failed POST stays `pending`; `php artisan hrm:retry-device-sync-events` (every 5 min) resends it with
   the same `request_id`, so the device app answers with the original report.
   `INTEGRATION_DEVICE_SYNC_MAX_ATTEMPTS` (5) and `INTEGRATION_DEVICE_SYNC_EXPIRE_HOURS` (24) bound it.
2. **This app → the terminal** (device delivery). An offline device keeps a `device_user_change_tasks` row with
   its exact `erp_employee_id` + `attendance_device_id`. `php artisan devices:retry-user-changes` (every 5 min,
   backoff `5, 15, 30, 60, 120, 240` min, 6 attempts, 24 h expiry) replays **only that pair**. It never reads the
   ERP directory or a device roster, so a returning terminal receives the change it missed and nothing else.

## How a device user's name is produced and kept current

The name on a terminal is derived, never typed. In order:

1. **Compose** — `ErpEmployee::deviceDisplayName()` builds `Abdul Karim (233)`; `233` is the emp code with `emp-`
   stripped, falling back to the internal `erp_employee_id`.
2. **Normalise for the firmware** — `App\Support\Devices\DeviceSafeName` makes it ASCII and fits the vendor budget
   (24 B ZKTeco, 32 B Hikvision), preserving the `(233)` tail. See
   [`DEVICE_USER_SYNC.md`](DEVICE_USER_SYNC.md) §6a.
3. **Store and queue** — `DeviceCommandQueue::queueUserRegistration()` writes the normalised name to the local
   roster row *and* queues `DATA UPDATE user … Name=`. The local row is what the sync page displays, so it always
   mirrors what was last sent, not what the device has confirmed.
4. **Deliver** — the terminal collects it on `getrequest` (or `service_control`).
5. **Report back** — the terminal uploads its roster; `ZktecoDeviceUserImportService` overwrites the local name with
   whatever the device stored.
6. **Converge** — the next incremental run compares the stored name to the normalised display name and re-queues a
   mismatch.

A rename can silently stop in exactly two places, and they are distinguishable:

| Stop point | Symptom | Investigate |
| --- | --- | --- |
| Server (rename guard) | Local roster row keeps the old name | `renameAttemptsForName()`, sync scope, directory |
| Device (firmware budget) | Local row updated, terminal still old | polling, outbox backlog, the 24-byte ASCII budget |

## Data written here

| Table | Purpose |
|---|---|
| `erp_employees.employment_status` / `status_changed_at` | Local active/terminated truth |
| `device_user_change_batches` | One row per request: `request_id`, action, source, stored report |
| `device_user_change_tasks` | One row per employee×device×action, with status/attempts/backoff |

`source` values: `hrm_approval`, `hrm_termination`, `manual_purge`.

## Nightly reconciliation (safety net)

HRM lifecycle events plus the retry cron cover the normal path; the nightly job is the
safety net for a missed approval event or a device that was offline past the retry window.
Every day at **00:00 local** (`APP_TIMEZONE`, default `Asia/Dhaka`) the scheduler runs:

```bash
php artisan devices:nightly-sync
```

1. **Directory refresh** — the same `ErpMasterDataSyncService::sync()` that
   `zkteco:sync-erp-master-data --force` runs, so the approved HRM directory (and its
   terminated sweep) is current before anything is pushed. If the refresh fails, the
   failure is recorded on the ERP sync status and logged, and step 2 still runs from the
   existing mirror.
2. **Device push** — `DeviceUserSyncService::syncAll()`: every active employee × every
   approved ZKTeco/Hikvision device, incremental (device-first), so only missing, renamed,
   or face-owing users are queued.

Gates: `DEVICE_NIGHTLY_SYNC_ENABLED` (default `true`) and `DEVICE_NIGHTLY_SYNC_SCHEDULE`
(default `00:00`). Manual run: `php artisan devices:nightly-sync`. The scheduled entry
uses `withoutOverlapping()` and `runInBackground()`, like the other daily jobs.

## Deployment notes

- **Plesk host (`attendance.ciphercall.dev`)**: after deploy run `php artisan migrate --force` and confirm
  `php artisan schedule:list` shows `devices:retry-user-changes`. Both sides must share the same
  `INTEGRATION_SERVICE_TOKEN`; an empty token disables the endpoint (401).
- **Docker stack**: the `scheduler` container runs `schedule:work`, so the retry is automatic. Keep
  `DEVICE_CHANGE_RETRY_ENABLED=true` unless you want manual only.
- **HRM**: `QUEUE_CONNECTION=sync` there by design — the notify is an inline HTTP call with a 5 s timeout, and
  the outbox (not a queue worker) is what retries a failed call.
