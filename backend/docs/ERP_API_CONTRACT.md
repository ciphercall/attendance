# ERP API contract (for hrm developers)

This document specifies the HTTP endpoints **hrm** must expose so **attendance-automation** can fetch sector and employee master data. The new app consumes these via `App\Services\Erp\ErpApiClient`.

**Do not implement attendance, ZKTeco, or user-admin APIs in hrm for this integration** — those remain local in the new app.

---

## Authentication

All endpoints require a service-account JWT:

```http
Authorization: Bearer <ERP_API_TOKEN>
Accept: application/json
```

The new app stores the token in `ERP_API_TOKEN` and the ERP base URL in `ERP_API_BASE_URL` (e.g. `http://127.0.0.1:8003`).

---

## Field aliases

The consumer accepts canonical names below. Aliases are optional for backward compatibility.

| Canonical | Aliases |
|-----------|---------|
| `id` | `sectorId`, `employeeId` |
| `name` | `sectorName`, `employeeName` |
| `emp_code` | `empCode`, `employeeCode` |
| `managed_sector_ids` | `managedSectorIds` |

---

## Endpoint summary

| # | Method | Path | Status in hrm | Priority |
|---|--------|------|-------------------|----------|
| 1 | GET | `/api/v1/allsectors` | Exists | Confirm compatible |
| 2 | GET | `/api/v1/getsectorlisturl` | Exists | Confirm compatible |
| 3 | GET | `/api/v1/employee/list` | **New** | P0 — required |
| 4 | GET | `/api/v1/users/{userId}/managed-sector-ids` | **New** | P1 — recommended |

---

## 1. Approved sectors (dropdowns)

**Status:** Already implemented in hrm (`SectorController::getApprovedSectors`).

| | |
|---|---|
| **Method / path** | `GET /api/v1/allsectors` |
| **Query params** | None |
| **Used by** | Register User, Attendance Devices (approve), Attendance Supervisors |

### Response `200`

```json
{
  "data": [
    { "id": 1, "name": "Head Office" }
  ]
}
```

### Rules

- Only sectors with `status = approved`
- `id` must be `sectors.id` (stored as `sector_id` in the new app)
- Extra fields (`isFarm`, etc.) are ignored

### Current hrm shape

`{ "data": [{ "id", "name", "isFarm" }] }` — **compatible**

---

## 2. Full sector list (validation)

**Status:** Already implemented in hrm (`SectorController::getSectorList`).

| | |
|---|---|
| **Method / path** | `GET /api/v1/getsectorlisturl` |
| **Query params** | None required (ignore `mealProvider` / `salesPoint` for this integration) |
| **Used by** | Device approval — `ErpApiClient::sectorExists()` |

### Response `200`

```json
{
  "data": [
    { "id": 1, "name": "Head Office", "code": "HO-01" }
  ]
}
```

### Rules

- Approved sectors only
- `code` is optional

### Current hrm shape

`{ "data": [{ "id", "name", "isFarm", "isMealProvider", "isSalesPoint" }] }` — **compatible** (no `code` field is fine)

---

## 2a. Approved employee-facility directory (authoritative roster)

**Status:** **Implemented** in hrm (`GET /api/v1/empfacility`, route name `integration.empfacility.index`). This is the source of the `erp_employees` mirror and of who may sit on a terminal.

| | |
|---|---|
| **Method / path** | `GET /api/v1/empfacility` |
| **Query params** | `status=approved`, `limit` (max `1000`), `page`; optional `sectorId`, `employeeId`, `startDate`/`endDate` |
| **Auth** | JWT, service token, or tokenless master-data read (route listed in `config/integration.php` `public_master_data_route_names`) |
| **Used by** | `ErpApiClient::fetchApprovedEmployeeDirectory()` → `ErpMasterDataSyncService::sync()` |

### Response `200`

```json
{
  "message": "Success!",
  "data": [
    {
      "id": 2381,
      "employeeName": "Md. Al Amin (emp-2356)",
      "employeeIdString": "emp-2356",
      "employeeId": 2356,
      "sector": { "id": 12, "name": "Head Office" },
      "department": { "id": 3, "name": "Engineering" },
      "designation": { "id": 8, "name": "Asst. Supervisor" },
      "status": "approved"
    }
  ],
  "totalCount": 617,
  "meta": { "current_page": 1, "last_page": 1, "per_page": 1000, "total": 617 }
}
```

### Rules

- `employeeId` is the numeric HRM employee id and becomes the device PIN / `employeeNo`.
- `employeeIdString` is the `emp-XXXX` code; `employeeName` carries a trailing ` (emp-XXXX)` that the sync strips before storing.
- `status` filters the **facility** row (`employee_facilities.status`), a different lifecycle from `employees.status`. A terminated employee's facility becomes `inactive`.
- Some resource fields dereference relations without null guards; a facility row with an orphaned employee can error server-side. The client skips rows whose `employeeId` is empty.

---

## 3. Employee search

**Status:** **Implemented** in hrm. The attendance app prefers the richer sector-scoped endpoint below.

Legacy fallback in the attendance app: `GET /api/v1/getemployeelisturl` (full dump, no sector filter).

| | |
|---|---|
| **Primary path (Register User)** | `GET /api/v1/getEmployeeListSearchinfo` |
| **Alternate paths** | `GET /api/v1/getEmployeeListSearch`, `GET /api/v1/employee/list` |
| **Used by** | Register User page, Attendance Requests grid (name lookup), `GET /api/zkteco/employee-options`, user registration API |

### 3a. Sector employee search (Register User primary)

| | |
|---|---|
| **Method / path** | `GET /api/v1/getEmployeeListSearchinfo` |
| **Query params** | `sector_id` (required), optional `search`, `limit` |

### Response `200`

```json
{
  "data": [
    {
      "emp_id": "emp-1904",
      "first_name": "Jane",
      "last_name": "Doe",
      "join_date": "2009-04-29",
      "gross_salary": "235000.00",
      "department": "Sales & Marketing",
      "designation": "General Manager"
    }
  ]
}
```

### PIN rule (critical)

- **ZKTeco device PIN** = numeric suffix of `emp_id` (e.g. `emp-1904` → PIN `1904`)
- The attendance app maps this to internal `employee_id` / `pin` fields via `ErpApiClient::parseEmpIdPin()`

### 3b. Compact employee search (legacy contract)

| | |
|---|---|
| **Method / path** | `GET /api/v1/getEmployeeListSearch` |
| **Contract alias** | `GET /api/v1/employee/list` |

### Query parameters

| Param | Type | Required | Description |
|-------|------|----------|-------------|
| `search` | string | No | Partial match on `first_name`, `last_name`, or `emp_id` (aliases: `q`, `full_name`) |
| `sectorId` | integer | No | Only employees with an approved `employee_facilities` row for this sector (alias: `sector_id`) |
| `limit` | integer | No | Default `50`, max `100` |

### Response `200`

```json
{
  "data": [
    {
      "id": 42,
      "name": "Jane Doe",
      "emp_code": "emp-042"
    }
  ]
}
```

### Business rules (critical)

- `id` = `employees.id` (primary key) — this becomes the **ZKTeco device PIN**
- `name` = display name: `trim(first_name + ' ' + last_name)`
- `emp_code` = `employees.emp_id` (optional but recommended)
- Only `employees.status = approved`
- When `sectorId` is set: join `employee_facilities` where `sectorId` matches and facility `status = approved`
- Empty result: `{ "data": [] }` with HTTP `200` (not 404)

### Attendance app fallback order

1. `GET /api/v1/getEmployeeListSearchinfo` (sector required; PIN from `emp_id` suffix)
2. `GET /api/v1/getEmployeeListSearch`
3. `GET /api/v1/employee/list` (same handler as #2)
4. `GET /api/v1/getemployeelisturl` (client-side tokenized search only; sector filter unavailable)

### Errors

- `401` — missing or invalid JWT

---

## 4. Managed sector IDs per user

**Status:** **Not implemented** — must be added.

Data exists in hrm table `user_manages_sectors` (`userId`, `sectorId`). `GET /api/v1/get-my-info` does not return `managed_sector_ids`.

| | |
|---|---|
| **Method / path** | `GET /api/v1/users/{userId}/managed-sector-ids` |
| **Path param** | `userId` = `hrm.users.id` |
| **Used by** | Sector-scoped ACL on attendance pages and ZKTeco register (non-admin users) |

### Why not `get-my-info`?

The new app calls ERP with a fixed **service token** (`ERP_API_TOKEN`), not the logged-in user's JWT. `GET /api/v1/get-my-info` with the service token always describes the **service account**, not each web user.

### Response `200`

```json
{
  "managed_sector_ids": [1, 3, 7]
}
```

### Rules

- Values from `user_manages_sectors.sectorId` for that `userId`
- Empty array if user manages no sectors: `{ "managed_sector_ids": [] }`
- `404` if `userId` does not exist

### Alternative (acceptable)

Extend `GET /api/v1/get-my-info` to accept `?userId={id}` when called with a service token and return `user.managed_sector_ids`.

### User ID mapping

New app `users.id` is **not** the same as hrm `users.id`. The new app stores the ERP user id in `users.erp_user_id` when sector ACL should be mastered in ERP.

---

## Pages in the new app that use these endpoints

| Page / feature | Endpoints |
|----------------|-----------|
| `/zkteco/register-user` | #1, #3 |
| `/attendance-devices` | #1, #2 |
| `/attendance-supervisors` | #1 |
| Sector ACL (attendance + register) | #4 (optional; local `user_manages_sectors` fallback) |

---

## Enabling the bridge in the new app

After hrm delivers endpoints 3 and 4:

```env
ERP_API_ENABLED=true
ERP_API_BASE_URL=http://127.0.0.1:8003
ERP_API_TOKEN=<service_jwt_from_hrm_login>
```

Until then, keep `ERP_API_ENABLED=false`. Sector dropdowns and employee search will be empty — expected behavior.

See also: [ERP_INTEGRATION.md](ERP_INTEGRATION.md)
