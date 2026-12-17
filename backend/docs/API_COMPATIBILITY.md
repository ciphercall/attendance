# API Compatibility Map

## Authorization

**Public integration API (no JWT):**

- `/api/v1/attendance-requests*`
- `/api/v1/attendance-devices*`
- `/api/v1/mobile/*`
- `/api/zkteco/*`

See [INTEGRATION_API.md](INTEGRATION_API.md). Controlled by `INTEGRATION_API_PUBLIC=true` (default).

**Mirror intake (cross-domain, no auth guard):**

- `POST /api/v1/integration/mobile-attendance-day` — sits outside the auth middleware like the rest of the
  integration surface. A bearer token is accepted (the outbound job sends `INTEGRATION_SERVICE_TOKEN`,
  falling back to `ERP_API_TOKEN`) but is never required, so a companion server we cannot reconfigure still
  converges. The endpoint is idempotent and never deletes or approves.

**JWT required:**

- Admin/user routes: `/api/v1/users`, roles, permissions, SMS, etc.
- `/api/v1/attendance-supervisor-assignments*` (when used from this app)
- `GET /api/v1/get-my-info`, login/logout

`GET /api/v1/get-my-info` returns flattened `permissions` and `managed_sector_ids`.

Super Admin / `is_super_admin` / `is_admin` bypass all permission checks.

## Auth and profile

- `POST /api/v1/login`
- `POST /api/v1/a/login` (ERP-compatible alias)
- `GET /api/v1/get-my-info`
- `POST /api/v1/logout`
- `GET /api/v1/logout` (ERP-compatible alias)

## Machines & attendance

- `GET /api/v1/attendance-requests`
- `POST /api/v1/attendance-requests`
- `GET /api/v1/attendance-requests/{id}`
- `POST /api/v1/attendance-requests/{id}/supervisor-decision`
- `POST /api/v1/attendance-requests/{id}/hr-decision`
- `GET /api/v1/mobile/attendance-requests` (Android app; requires `employee_id`)
- `POST /api/v1/mobile/attendance-requests` (Android app self-punch; requires `employee_id`)
- `POST /api/v1/integration/mobile-attendance-day` (HRM → this app mirror; no auth guard)
- `GET/POST/PUT/DELETE /api/v1/attendance-supervisor-assignments*`
- `GET /api/v1/attendance-supervisor-assignments/options/list`
- `GET /api/v1/attendance-devices`
- `POST /api/v1/attendance-devices/{id}/approve` (requires `sector_id`; uses registry service)
- `POST /api/v1/attendance-devices/{id}/reject`
- `DELETE /api/v1/attendance-devices/{id}`
- `GET /api/v1/attendance-devices/registered-faces`
- `GET /api/v1/sector-attendance` (public; sector employees with in/out records, GPS lat/lng + address, check-in/out icons, attendance type for a date range)

### Mobile self-punch contract

`POST /api/v1/mobile/attendance-requests` keeps its request fields (`employee_id`, `direction` `in|out`,
optional `requestType`, `attDate`, `requestedInTime`, `requestedOutTime`, `lat`, `lng`, `address`,
`face_verified`, `reason`, `deviceIdentifier`, `deviceName`, `deviceModel`, `deviceVendor`). It answers `201`
with the stored row **and** what actually reached it:

```json
{
  "success": true,
  "message": "Attendance request submitted successfully.",
  "request": {
    "id": 4211,
    "attDate": "2026-11-25",
    "requestType": "self_punch",
    "deviceType": "android",
    "requestedInTime": "2026-11-25 09:02:11",
    "requestedOutTime": "2026-11-25 17:41:05",
    "status": "requested",
    "workflowStage": "Awaiting Team Leader"
  },
  "effective": {
    "inTime": "2026-11-25 09:02:11",
    "outTime": "2026-11-25 17:41:05",
    "timeAdjusted": false,
    "status": "recorded",
    "warnings": []
  }
}
```

- `effective.status`: `recorded` (the sent stamp is the stored value), `adjusted` (the server receive time
  replaced a client stamp that was in the future), `discarded` (the row kept another value for that side of the
  day, e.g. an earlier in or a later out is already stored).
- `effective.timeAdjusted`: the stored out came from the server-time clamp (`ZKTECO_CLAMP_FUTURE_EVENT_SECONDS`,
  default 120). Server receive time stays the source of truth — a future device stamp is never trusted.
- `effective.warnings`: plain-text notes (clamp applied, in backfilled from an out-only punch, another writer's
  out kept). An out-only punch stores `in = out = punch`; it is never dropped.
- `request.status`: the mobile alias `requested` for a pending row, otherwise the real status. A duplicate or
  mirrored punch that changed no time does not reopen an approved/rejected day.

### HRM → this app mirror

**HRM (`hrm`) stays the single mobile sink**; this app keeps a copy so a mobile day survives an HRM
outage. `POST /api/v1/integration/mobile-attendance-day` is a host-to-host, service-token endpoint:

```json
{"employeeId": 1042, "attDate": "2026-11-25", "inTime": "2026-11-25 09:02:11",
 "outTime": "2026-11-25 17:41:05", "requestType": "self_punch", "origin": "hrm"}
```

Response `200`:

```json
{"employeeId": 1042, "attDate": "2026-11-25", "inTime": "2026-11-25 09:02:11",
 "outTime": "2026-11-25 17:41:05", "changed": true}
```

- Span merge on the one `(employee_id, request_date)` row: in = earliest, out = latest. In-only and out-only
  days are accepted; nothing is ever deleted.
- `changed: true` sets `status` / `supervisor_status` / `hr_status` to `pending` and `workflow_stage` to
  `Requested`. `changed: false` writes nothing, so a repeated ingest cannot reopen an approved day.
- A missing day is created with `device_type: android` and `request_type` from the request. A day another
  writer owns becomes `mixed`, and `mirrored_at` is stamped so it is never forwarded back.
- Errors: `422` for an unknown `employeeId` (not in `erp_employees`) or a malformed date
  (`attDate` `Y-m-d`, times `Y-m-d H:i:s`). There is no auth code: the route is outside the guards.

Outbound (`zkteco` → HRM) is `App\Jobs\MirrorMobileDayToHrm`, queued after a mobile punch and swept every 15
minutes by `attendance:mirror-mobile`. It posts the same contract with `origin: zkteco` and stamps
`mirrored_at` only on a 2xx.

## User and admin compatibility endpoints
- `GET /api/v1/user/list`, `GET /api/v1/user-single/{id}`, `POST /api/v1/user/store`, etc.
- Roles: `GET /api/v1/get_roles`, `POST /api/v1/add/role`, etc.
- Permissions: `GET /api/v1/get_permissions`, etc.
- User activity: `GET /api/v1/get/list`, etc.
- Log activity: `GET /api/v1/get/log/list`, etc.

## Settings

**Removed from this app** (use ERP `hrm` APIs directly or via ERP client instead):

- `/api/v1/sectors*`, `allsectors`, `/api/v1/shift*`, `/api/v1/hrsetting*`

**ERP proxy BFF routes** (forward user JWT to `hrm`; see [TEAM_ATTENDANCE_DETAILS_PARITY.md](TEAM_ATTENDANCE_DETAILS_PARITY.md)):

- `GET /api/v1/getsectorlisturl`
- `GET /api/v1/empfacility`
- `GET /api/v1/team-attendance-details` (merges zkteco `new_attendance_requests` overlay)

Sector/employee lookups for other UI flows are via `ErpApiClient` → ERP base URL (`docs/ERP_INTEGRATION.md`).

**Local:**

- `GET/POST/PUT/DELETE /api/v1/sms*`
- `POST /api/v1/sms/status/update/{id}`

## ZKTeco APIs (public integration)

- `GET /api/zkteco/stats`
- `GET /api/zkteco/access-events`
- `GET /api/zkteco/device-status`
- `GET /api/zkteco/users`
- `GET /api/zkteco/raw-logs`
- `GET /api/zkteco/timeline`
- `GET /api/zkteco/raw-logs-list`
- `GET /api/zkteco/known-devices`
- `GET /api/zkteco/registration-options`
- `GET /api/zkteco/employee-options`
- `GET /api/zkteco/device-users-list`
- `GET /api/zkteco/registration-stats`
- `GET /api/zkteco/command-status/{device_sn}/{pin}`
- `POST /api/zkteco/register-user`
- `POST /api/zkteco/sync-device-users`
- `PUT /api/zkteco/device-users/{id}`
- `DELETE /api/zkteco/device-users/{id}`

Integration responses for **HRM frontend** include frontend aliases (`today_events`, `total_users`, tab keys `events`/`states`/`users`, registration `devices[]`, command `summary`). See [INTEGRATION_API.md](INTEGRATION_API.md).

## Device protocol callbacks (public)

- `/iclock/cdata`, `/iclock/registry`, `/iclock/getrequest`, `/iclock/getreq`
- `/iclock/service/control`, `/iclock/devicecmd`, `/iclock/querydata`
- `/iclock/push`, `/iclock/ping`, `/iclock/fdata`, `/iclock/exchange`
- `/iclock/{any}` fallback
