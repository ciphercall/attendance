# Team attendance details parity

HRM route: `/single-employee-attendance-details`  
zkteco Livewire route: `/machines-attendance/single-employee-attendance-details`

## BFF endpoints (zkteco public `v1`)

| Endpoint | Source |
|----------|--------|
| `GET /api/v1/getsectorlisturl` | ERP proxy |
| `GET /api/v1/empfacility` | ERP proxy |
| `GET /api/v1/team-attendance-details` | ERP proxy + zkteco `new_attendance_requests` merge; if the ERP payload omits an employee that has local attendance requests, the aggregator adds a placeholder row and overlays the punches. Placeholders are only added for IDs in the requested `employee_ids` list, so selecting a single employee does not leak other employees. HRM-backed callers pass `include_placeholders=0` to keep the payload to the HRM roster and skip profile lookups |

Auth: forward HRM user JWT via `Authorization: Bearer`.

## Punch-truth status (empty Present)

HR dual-write can store `attendanceType=Present` with null or blank `inTime`/`outTime` (sheet only). Team Attendance is **punch-truth**:

- After ERP merge + local `new_attendance_requests` overlay, **Present** with no in/out (null, empty, or whitespace-only strings) and `workMinutes <= 0` is normalized to **absent** (Status column and summary counts).
- **Holiday** / **Leave** without punches are unchanged.
- If a local request supplies punches, Present stays Present.

ERP heal for stored rows: `php artisan attendance:repair-empty-present --pretend` then `--force` on `hrm` (sets matching detail rows to `absent`; skips days that still have `new_attendance_logs` punches). UI read-path normalize on zkteco is enough once php-fpm loads the Aggregator; footer SHA alone does not prove that (see `DATA_LIFECYCLE.md` auto opcache / `/zkteco-pc.php`).

## Full-page overlay safeguards

When no employee is selected (`employee_ids` omitted) the BFF processes the whole page
(all employees × date range). The aggregator keeps that bounded and consistent with HRM:

- **GPS accuracy** (`loadNearbyGpsAccuracy`): only terminal local requests missing coords with a
  `requested_in_time` are considered; `mobile_location_pings` are read via `DB::table` with only
  `employee_id, captured_at, accuracy_m`, anchored to the needs' time window (±120 min), streamed
  with a 50,000-row scan cap (logs and returns partial accuracy instead of stalling).
- **Summary counts** match HRM's `TeamAttendanceDetailsService::categorizeDayForCounts`: empty
  weekend (ISO Fri/Sat), future and pre-joining days count as `nonWorkingCount` (not absent);
  punch presence still wins; `totalWorkingDays = max(0, days − holidays − nonWorking)`.
- **Pagination meta** preserves the ERP `meta.total` / `last_page`; only genuinely appended
  placeholders increase `total`.
- **Shift windows** are prefetched in chunks of 500 ids through
  `GET /api/v1/integration/employee-shift-windows-bulk` (HRM lists route name
  `integration.employeeShiftWindowsBulk` in `public_master_data_route_names`, matching the single
  shift route, so the tokenless bulk read works and lateness uses real shifts instead of the
  office-start fallback).

## Attendance history report (now overlaid on the request path)

HRM route `/attendance-history-report` calls `hrm`
(`GET /api/v1/attendance-history-report`). HRM now pulls this BFF server-to-server
(`TeamAttendanceOverlayClient`, explicit page `employee_ids`, `include_placeholders=0`) and uses
the merged employees before deriving `dayStatus`, absences and summary; on any overlay failure it
falls back to the HRM-only grid. Device fields left at day level by older BFF payloads are
normalized into `inDeviceType`/`outDeviceType` in HRM, so "No ZKTeo punch" disappears without
waiting for a ZKTeco deploy. The history overlay needs **no queue and no `.env` change** on Plesk.

The mirror path still exists and is useful for HRM-side history (it does not run on Plesk with no
queue/scheduler):

- `MirrorMobileDayToHrm` accepts `zkteco`/`hikvision`/`mixed`/`android` with
  `zkteco_daily_span`/`hikvision_daily_span` request types and posts device
  provenance (type, serial, per-side device) to HRM.
- `AttendanceRequestWorkflowService::mergeDailySpanRequest()` dispatches the
  mirror after each successful write (post-transaction), covering ZKTeco
  rtlog/transaction ingest and Hikvision push/pull alike.
- `attendance:mirror-mobile` sweep covers all unmirrored day types
  (backfill: `--days=90`).
- HRM's receiver merges by employee+day, so a machine day and a mobile day on
  the same date converge into one `mixed` row there. `mirrored_at` is stamped
  only on a true 2xx (a redirect now fails the job instead of stamping).

Deploying the mirror needs no new env on this side beyond the existing
`INTEGRATION_HRM_BASE_URL` / `INTEGRATION_SERVICE_TOKEN`; on HRM, provision
`INTEGRATION_SERVICE_TOKEN` (same value) to enforce the bearer.

## HRM integration client

`HRM frontend/src/services/integration/TeamAttendanceIntegrationService.js` calls HRM
same-origin first `GET /api/v1/team-attendance-details` through `erpAxios` (HRM is primary), then
best-effort merges the overlay from HRM's same-origin proxy
`GET /api/v1/team-attendance-details-zkteco` (which server-to-server calls this BFF). The browser
no longer calls `attendanceApiBase` (attendance.ciphercall.dev) directly, so the cross-origin CORS
preflight in production no longer blocks readings; a failed overlay leaves the HRM grid intact.

## ERP bulk APIs

See `hrm/docs/TEAM_ATTENDANCE_INTEGRATION_API.md`.