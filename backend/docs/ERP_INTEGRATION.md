# ERP Integration

ERP (`hrm`) remains the **source of truth**. This app keeps a **synced read-only local mirror** of sectors, departments, designations, and employees (`erp_sectors`, `erp_departments`, `erp_designations`, `erp_employees`) so the Attendance Requests grid can show sector/designation/department without Livewire ERP waits. Redis caches remain a fast layer on top.

**Full API contract for hrm developers:** [ERP_API_CONTRACT.md](ERP_API_CONTRACT.md)

## Local master-data mirror

| Table | Source |
|-------|--------|
| `erp_sectors` | `GET /api/v1/allsectors` |
| `erp_employees` | `GET /api/v1/empfacility?status=approved` (approved employee-facility rows, paged) + per-sector `GET /api/v1/getEmployeeListSearchinfo` for department/designation enrichment |
| `erp_departments` / `erp_designations` | Name catalogs derived from searchinfo designation/department strings |

Sync command: `php artisan zkteco:sync-erp-master-data --force` (or `--pretend`). The 15-minute repair job runs the same sync when `ZKTECO_ATTENDANCE_REPAIR_MASTER_SYNC_ENABLED=true` (default). Disable with that env set to `false`, or use `--skip-master-sync` on the repair command.

### What counts as approved

The approved roster is **HRM's employee-facility list** (`GET /api/v1/empfacility?status=approved`), not the employees page. A facility row is the employee's posting record (`employee_facilities.employeeId` → `employees.id`, `sectorId`, `status`), and it is authoritative: an employee whose facility row is not approved (or missing) is marked terminated in the local mirror by the sweep and is no longer synced to devices. The sweep keeps its ratio guard (`erp.prune_missing_min_ratio`) so a truncated HRM response cannot wipe the roster.

Each facility row maps to the mirror as: `employeeId` → `erp_employee_id` (and the device PIN), `employeeIdString` (`emp-XXXX`) → `emp_id`, `employeeName` (with the ` (emp-XXXX)` suffix stripped) → `name`, `sector.id` → `sector_id`, nested `department.name` / `designation.name` → the name catalogs. Page size is `ERP_FACILITY_PAGE_LIMIT` (default and HRM max `1000`); every page in `meta.last_page` is read.

A failed fetch (network error or non-2xx) is **not** a silent zero: the client records it and the sync line on the
Device User Sync page reads e.g. `HRM returned HTTP 500 for the facility list — the mirror was left unchanged`. The
sweep is skipped in that case, so a transient HRM failure cannot terminate the roster.

There is **no** Settings CRUD for these tables.

## Configuration

Set in `.env`:

| Variable | Purpose |
|----------|---------|
| `ERP_API_ENABLED` | Turn bridge on/off (keep `false` until hrm delivers pending endpoints) |
| `ERP_API_BASE_URL` | ERP base URL (e.g. `http://127.0.0.1:8003`) |
| `ERP_API_TOKEN` | Optional for master-data enrichment (hrm enables tokenless master-data by default). Still required for team-attendance / empfacility ERP proxies unless callers send a user JWT. |
| `ERP_API_TIMEOUT` | HTTP timeout seconds |
| `ERP_API_CACHE_TTL` | Sector list cache TTL seconds |
| `ERP_FACILITY_PAGE_LIMIT` | Page size for the approved employee-facility directory (default `1000`, HRM's max) |

Config file: `config/erp.php`.

Example for **public integration API** consumers (HRM frontend, other cross-domain apps):

```env
ERP_API_ENABLED=true
ERP_API_BASE_URL=http://127.0.0.1:8003
ERP_API_TOKEN=<service_jwt_from_hrm_login>   # optional when hrm exposes tokenless master-data routes
```

When `ERP_API_TOKEN` is empty, attendance-request sector/employee enrichment uses tokenless master-data on hrm (enabled by default): `GET /api/v1/allsectors`, `GET /api/v1/getEmployeeListSearchinfo`, `GET /api/v1/empfacility` (approved-facility directory sync, route name `integration.empfacility.index`), and `GET /api/v1/integration/zkteco/resolve-pin/{pin}` (route name `integration.zkteco.resolvePin`). Team attendance proxies still need `ERP_API_TOKEN` or a forwarded user JWT.

**Linux note:** hrm must autoload `App\Services\ZKTeco\ZktecoPinResolverService` (folder `app/Services/ZKTeco`). A mismatched `Zkteco` namespace causes HTTP 500 on Linux only.

The integration API prefers `ERP_API_TOKEN` or the request bearer token when present. Web UI can use the ERP auth bridge session token when available.

Example (disabled until ERP endpoints are ready):

```env
ERP_API_ENABLED=false
ERP_API_BASE_URL=http://127.0.0.1:8003
ERP_API_TOKEN=
```

## API mapping

| ErpApiClient method | ERP endpoint | Status | Use |
|---------------------|--------------|--------|-----|
| `getApprovedSectors()` | `GET /api/v1/allsectors` | Exists in hrm | Approved sectors for dropdowns |
| `getSectorList()` | `GET /api/v1/getsectorlisturl` | Exists in hrm | Full sector list for validation |
| `searchEmployees()` / `employeesForFilter()` | `GET /api/v1/getEmployeeListSearchinfo` (sector batch + search) | **Live in hrm** | Register User wizard (full sector list + client-side filter), attendance grid name lookup; PIN = numeric suffix of `emp_id` |
| `searchEmployees()` (fallback) | `GET /api/v1/getEmployeeListSearch` (alias `/employee/list`) | **Live in hrm** | Used when searchinfo unavailable |
| `getManagedSectorIdsForUser()` | `GET /api/v1/users/{erpUserId}/managed-sector-ids` | **Pending hrm** | Sector ACL (requires `users.erp_user_id`; falls back to local `user_manages_sectors`) |

## User mapping for managed sectors

Local `users.id` differs from hrm `users.id`. Set `users.erp_user_id` to the matching hrm user id when sector assignments should be read from ERP endpoint #4.

When `erp_user_id` is null or ERP is disabled, managed sectors come from the local `user_manages_sectors` table.

## Sector IDs in this app

`sector_id` remains on attendance devices, supervisor assignments, and requests as an **opaque integer** validated against ERP sector responses when the bridge is enabled.

When ERP is unavailable or disabled:

- Cached sector lists are used when present.
- UI shows a non-blocking warning.
- Sector-assignment actions are blocked only when the sector list is empty.

## Removed local modules

The following were removed from this codebase (use ERP instead):

- Local `sectors`, `shifts`, `hr_settings` tables and CRUD
- Settings nav items for sectors / shifts / HR
- API routes `/api/v1/sectors*`, `/api/v1/shift*`, `/api/v1/hrsetting*`

SMS settings remain local.

## Troubleshooting

### 500 on Attendance Devices after volume restore

Symptom: `/machines-attendance/attendance-devices` returns HTTP 500; Laravel log shows `ErpApiClient::getApprovedSectors(): Return value must be of type Collection, __PHP_Incomplete_Class returned`.

Cause: Redis volume restored from an older deployment cached Laravel `Collection` objects under `erp.sectors.approved` or `erp.sectors.list`. After a PHP or app upgrade, those entries cannot be unserialized.

Fix (immediate):

```bash
docker compose -p attendance exec api php artisan cache:clear
```

Prevention: `ErpApiClient::rememberSectorRows()` caches plain arrays and forgets non-array/corrupt entries on read (July 2026+). Run `cache:clear` once after any Redis volume clone or major image upgrade.
