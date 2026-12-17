# Architecture

## Application layers

- Web UI: Blade + Livewire pages for attendance, admin, SMS, ZKTeco, and Reports modules.
- Web auth: session-based login/logout for Livewire pages (`/login` + protected route groups).
- App shell: sticky topbar (user dropdown) + collapsible accordion sidebar (`resources/views/components/layout/*`).
- API layer:
  - `/api/v1/*` — authenticated app/admin APIs
  - `/api/zkteco/*` — ZKTeco dashboard and registration APIs (JWT)
  - `/iclock/*` — ZKTeco ADMS/iClock device callbacks (public, CSRF-exempt)
  - `/iot/*` — Hikvision PushSDK/OTAP device callbacks (device-authenticated, CSRF-exempt) — see `docs/HIKVISION_PUSH_SDK.md`
- ERP bridge: `App\Services\Erp\ErpApiClient` fetches sectors/employees from `hrm` (see `docs/ERP_INTEGRATION.md`).
- Data layer: PostgreSQL. A container deployment (`deploy/`, see [`../../deploy/README.md`](../../deploy/README.md)) runs the `database` queue against a shared Postgres 17 and Redis for cache and sessions; the legacy Plesk host ran the same `database` queue with the `file` cache — see `docs/PLESK_RUNTIME_RUNBOOK.md`.

## Module scope

- Machines & Attendance (requests, supervisors, devices, Android faces)
- Reports (Attendance App punches, Android analytics, geo trails, Farm & Dealer) — see `docs/REPORTS.md`
- User & Admin
- Settings (SMS only — sectors/shifts/HR via ERP)
- ZKTeco SenseFace 3A (iClock + dashboard + registration)
- Hikvision DS-K1T343 MinMoe (PushSDK/OTAP events + ISAPI command channel)
  - Two transports into one normaliser: `POST /Event` (push, real time) and
    `POST /ISAPI/AccessControl/AcsEvent` (pull, every 5 min via `hikvision:pull-events`).
    Both feed `HikvisionEventIngestionService::ingestPayload()`, so classification and the
    attendance gate cannot diverge. See `docs/HIKVISION_PUSH_SDK.md` §4.1.
- Cross-device user sync (ZKTeco + Hikvision): real status derived from the device command rows, bulk runs queued
  as a Laravel job with cache-backed progress, and biometric harvest/propagation scoped to the same vendor **and**
  device model. See `docs/DEVICE_USER_SYNC.md`.

## UI layer

- Design tokens and component classes: `resources/css/app.css`
- Shared UI components: `resources/views/components/ui/*`
- Permission-aware navigation: `config/navigation.php` (top-level groups with flat `children[]`, including **Markets, Dealers and Farms** and **Tracking and Reports**)
- Recovery-from-dump: `app/Console/Commands/ZktecoRecoverAttendanceFromDump.php`, wired from `ZktecoRepairAfterDeploySha`; Super Admin uploads dumps via [`public/zkteco-du.php`](../public/zkteco-du.php). See `DATA_LIFECYCLE.md` for the safety rules.

## Authorization layer

- Provider: `app/Providers/AuthServiceProvider.php`
- Permission registry: `config/permissions.php` + `database/seeders/PermissionSeeder.php`
- Route middleware: `permission:{key}` via `app/Http/Middleware/EnsurePermission.php`
- Data scoping: `app/Services/AccessControlService.php`
  - `applySectorScope()` using opaque ERP `sector_id` integers + `user_manages_sectors`
  - `applyAttendanceRequestScope()` for workflow-scoped requests
  - Sector validation via `ErpApiClient` when ERP bridge is enabled
- Livewire trait: `app/Livewire/Concerns/InteractsWithAccessControl.php`
- API trait: `app/Http/Controllers/Concerns/AuthorizesApiAccess.php`

## ZKTeco stack

```mermaid
flowchart TD
  Iclock["/iclock/* AdmsController"] --> Raw[zkteco_raw_logs]
  Raw --> Ingest[ZktecoAnalyticsIngestionService]
  Ingest --> Events[zkteco_access_events]
  Ingest --> Status[zkteco_device_statuses]
  Iclock --> Workflow[AttendanceRequestWorkflowService]
  Workflow --> Requests[new_attendance_requests]
  Iclock --> CmdQ[DeviceCommandQueue]
  CmdQ --> Commands[zkteco_device_commands]
  Registry[AttendanceDeviceRegistryService] --> Devices[new_attendance_devices]
  Erp[ErpApiClient] --> Livewire[Livewire pages]
  Erp --> Registry
```

See `docs/ZKTECO_ACCESS_CONTROL.md` for endpoint and registry details.
