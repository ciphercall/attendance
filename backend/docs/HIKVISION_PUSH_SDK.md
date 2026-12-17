# Hikvision PushSDK (OTAP HTTPS PUSH) Integration

Last updated: November 12, 2026

Target device: **Hikvision DS-K1T343EFWX MinMoe face/fingerprint terminal**, firmware **V4.48.0_build260128**.

This document is the implementation contract for the Hikvision device layer in **attendance-automation**. It is based on the vendor resources supplied with the terminal:

- `Push SDK Access specifications` (OTAP HTTPS PUSH access protocol)
- `Push SDK_Access Control Protocol_20230927` (ISAPI command/event payloads)
- `Easy Configuration Push SDK` deck and `HikAccessPushDemo` reference server
- DS-K1T343 release note V4.48.0_build260128

The ZKTeco integration is unchanged and documented separately in [`ZKTECO_ACCESS_CONTROL.md`](ZKTECO_ACCESS_CONTROL.md).

Commissioning status, current verified state and the remaining attendance issue: [`HIKVISION_HANDOFF.md`](HIKVISION_HANDOFF.md).

## 1. Why PushSDK

The device is a **push client**: it connects out to the platform over HTTP/HTTPS, authenticates, uploads events in real time, and periodically fetches server commands. That matches the existing ZKTeco ADMS posture (device-initiated traffic), works behind NAT, and needs no native SDK on the server.

| Method | Verdict |
|---|---|
| **PushSDK / OTAP HTTPS PUSH** | **Selected.** Pure HTTP/JSON, two-way (events in, ISAPI commands out), carries person/card/face/fingerprint data. |
| ISUP 5.0 / OTAP port 7800 | Rejected: requires Hikvision's native SDK for server→device control. |
| ISAPI polling only | Not the primary path: needs server→device reachability, no inbound person/template sync. A thin ISAPI client remains available for diagnostics. |
| Hik-Connect cloud | Rejected: third-party cloud dependency and no local person/template control. |

## 2. Device configuration

On the terminal web UI:

**System Maintenance → System Management → Network → Device Access → PushSDK**

The PushSDK tab is separate from the OTAP/ISUP tab. The fields are:

| Field | Value |
|---|---|
| Enable | On |
| Protocol | HTTPS |
| Server IP Address | `attendance.ciphercall.dev` (the field accepts a hostname) |
| HTTPS Port | `443` |
| WebSockets Port | `443` (used only for live view/voice; events and commands use HTTP) |
| User Name | `admin` (or the configured `HIKVISION_PUSH_USERNAME`) |
| Password | `php artisan hikvision:push-key --show` (or `HIKVISION_PUSH_PASSWORD` when overridden) |

There is **no Device ID field** on the PushSDK tab. The terminal sends its own serial as `{DEVID}`; it is stored as `hikvision_devices.device_id`. The OTAP/ISUP tab's `Device ID` and `Encryption Key` belong to the other protocol and are not used by PushSDK.

User Name and Password are mandatory (red `*`). Leaving them empty keeps **Registration Status = Offline** because the server rejects unauthenticated PushSDK traffic. Save, refresh the page, and confirm **Registration Status = Online**. If it stays offline after the credentials are saved, check DNS/TLS and that the app URL responds at `/iot/{DEVID}/global/0-global/model/service/operate/PUSH/AuthInfo`.

### Device mode requirements (V4.48.0)

- **Platform Attendance must be enabled.** The DS-K1T343 V4.48.0 release note states: “Platform attendance will be disabled automatically after local T&A is enabled, vice versa.” If local T&A is on, the terminal can display PushSDK **Offline** and will not upload attendance events even when the server has an active PushSDK session. Open the terminal's **Platform Attendance** menu, enable it, and turn off local T&A/Attendance mode.
- **PIN mode:** if the platform should own the keypad PIN, set **Configuration → Security → Password Mode** to the platform-applied PIN mode. In device-set mode, a PIN pushed by the platform is invalid.
- **Attendance status:** with `Attendance Status Required` ON, enable at least one status category (`Enable On/Off Work` for check-in/check-out; optionally Break/Overtime), or the terminal shows **“Enable at least 1 attendance status”** and refuses to save Platform Attendance. For automatic in/out, turn `Attendance Status Required` OFF and keep `Attendance Mode = Auto`.
- **Event upload:** confirm authentication/attendance events are enabled in the terminal's Event settings.

### Cloudflare header case and fixed challenge

Cloudflare normalizes response header names to lowercase. The OTAP Login response requires the canonical `My-Custom-Challenge` header; a case-sensitive terminal firmware then loops `AuthInfo`/`Login` and never sends `CommandRequest`.

To keep the public URL `attendance.ciphercall.dev`, the app uses a **fixed challenge** and a Cloudflare **Response Header Transform Rule** that re-adds the canonical header with the same value:

- App: `config/hikvision.php` → `auth.static_challenge` = `3866745b5f45fa63dd22e2402364b9edf7702c4da4af4eccffb7a65867db521b`.
- Cloudflare → Rules → Transform Rules → Modify Response Header:
  - Match: `URI Path starts with /iot/`
  - Action: set static header `My-Custom-Challenge` = the same value.
  - Deploy.
- The header name must be canonical; the value must match exactly. The challenge is public, not a secret.
- Tradeoff: the challenge no longer rotates, so a captured `My-Custom-Auth` header could be replayed. Clear `static_challenge` (return to the rotating challenge) when the terminal can use a non-proxied endpoint or Spectrum that preserves header case.

The diagnostics panel's device row (`PushSDK status = registered`, recent `Last seen`) is the authoritative server-side connectivity signal. The terminal page's Registration Status can lag after a successful login; reload the page or reboot the terminal before assuming it is still offline.

## 3. Protocol endpoints

All routes are registered under the `api` middleware group from `routes/hikvision.php`, are CSRF-exempt, and are **device-authenticated** (not session-authenticated).

Base path: `/{prefix}/{DEVID}/global/0-global/model/service/operate/PUSH/`
Default prefix: `iot` (`HIKVISION_PUSH_PREFIX`).

| Operation | Method | Handler | Auth |
|---|---|---|---|
| `AuthInfo` | POST | `HikvisionPushController::authInfo` | none (returns challenge/salt) |
| `Login` | POST | `login` | challenge + PBKDF2 password |
| `CommandRequest` | POST | `commandRequest` | `My-Custom-Auth` |
| `CommandResult` | POST | `commandResult` | `My-Custom-Auth` |
| `Event` | POST | `event` | `My-Custom-Auth` |
| `Logout` | POST | `logout` | `My-Custom-Auth` |
| `UpgradeData` | POST | `upgradeData` | `My-Custom-Auth`; success envelope, no upgrade served |
| `UpgradeStatus` | POST | `upgradeStatus` | `My-Custom-Auth`; success envelope |
| anything else | ANY | `unknownOperation` | raw-logged, 404 |
| `/iot/health` | GET | closure | public liveness probe, no device data |

`GET {prefix}/health` returns `{"status":"ok","hikvision_push":true}`. It is a liveness probe only; it does not expose device or attendance data.

Every request is persisted first in `hikvision_raw_logs` (headers redacted, payload encrypted at rest by default) before parsing. Processing never blocks the protocol acknowledgement.

`CommandRequest` is the exception: it is a bodyless heartbeat sent every `commandInterval`, so it is
skipped by `raw_logs.skip_endpoints` (~17k rows/day per device otherwise) and liveness is tracked on
`hikvision_devices.last_seen_at`. A **rejected** request is always journalled regardless of that
list, so a 401 is never invisible. `AuthInfo`/`Login` stay journalled on purpose: frequent re-auth
is the signal that the challenge chain is broken.

### 3.1 Authentication

1. `AuthInfo` creates or updates the device registry row and returns:

```json
{
  "data": {
    "challenge": "<64 hex chars>",
    "iterations": 500,
    "salt": "<64 hex chars>",
    "isDataEncrypt": false,
    "securityVersion": []
  }
}
```

2. The device computes the login password:

```
passwordHash  = hex(SHA256(username + salt + password))
loginPassword = hex(PBKDF2-SHA256(passwordHash + challenge, salt, iterations, 64 bytes))
```

3. On success the platform returns `commandInterval`, `errorDelay`, and the response header **`My-Custom-Challenge`** (new 64-hex value).

4. Every later request carries **`My-Custom-Auth`**:

```
HexTostring(SHA256(passwordHash + currentChallenge))
```

5. The platform returns `My-Custom-Challenge` on **every** authenticated response, not only Login. The device chains the next request from it; if a response omits the header the device cannot continue and re-runs AuthInfo+Login before its next poll — which is what a login storm looks like.

   - **Rotating mode** (default, `auth.static_challenge` empty): a new 64-hex value per response, valid for `3 × commandInterval` (default 15s), single-use.
   - **Static mode** (active in production, see §2): the same fixed value every time, because Cloudflare lowercases response header names and the terminal requires the canonical `My-Custom-Challenge`. Consequence: the challenge does not rotate and a captured `My-Custom-Auth` can be replayed.

   A rejected request must return the spec's 401 JSON envelope. It previously returned a 500 HTML page because `finish()`/`encrypted()` type-hinted `Response` while the controller returns `JsonResponse`; the terminal cannot parse HTML, so it retried. Fixed in `34d5f69`.

Wrong passwords increment `login_attempts`; five failures lock the device for `HIKVISION_LOCK_SECONDS` (default 60).

### 3.2 HTTP data encryption

When the request URL carries `security`, `iv` and `random`:

- `security=3` → AES-128-CBC, `security=4` → AES-256-CBC (PKCS#7).
- `iv` is 32 hex characters (16 bytes).
- Key = first 16/32 bytes of `PBKDF2-SHA256(passwordHash + random, salt, iterations, 64 bytes)`.
- Request and response bodies are encrypted; `Content-Type` becomes `application/octet-stream`.

`HikvisionCrypto` implements both directions. If encryption is enabled but the body cannot be decrypted, the request is rejected and logged (`hikvision.decrypt_failed`); no plaintext fallback.

**Commissioning default:** `encryption.enabled` is `false` in `config/hikvision.php`. AuthInfo advertises `isDataEncrypt=false` and empty `securityVersion`; request/response bodies stay JSON while the Cloudflare tunnel still provides HTTPS transport. The diagnostics panel's recent-request table shows the request Content-Type: `application/json` means the device honoured the flag; `application/octet-stream` means it is still encrypting. Re-enable payload encryption after the terminal is stable. If the device accepts Login but never sends `CommandRequest`, the terminal may be rejecting the encrypted body or the HTTP/2-lowercased `my-custom-challenge` header; in that case point the terminal's PushSDK at a direct non-Cloudflare HTTP endpoint (production LAN IP:8111 or a DNS-only host) so the header case is preserved.

## 4. Event ingestion

`Event` carries up to 20 items:

```json
{
  "eventNum": 1,
  "eventList": [
    { "UUID": "...", "dataFormat": "jsonData", "data": "<base64 JSON>" }
  ]
}
```

Decoded payload (AccessControllerEvent):

```json
{
  "dateTime": "2026-11-11T09:15:00+06:00",
  "eventType": "AccessControllerEvent",
  "AccessControllerEvent": {
    "majorEventType": 5,
    "subEventType": 1,
    "inductiveEventType": "authenticated",
    "attendanceStatus": "checkIn",
    "employeeNoString": "1042",
    "cardNo": "1234567890",
    "serialNo": 42,
    "doorNo": 1,
    "currentVerifyMode": "face"
  }
}
```

Mapping rules (`HikvisionEventIngestionService`):

- `attendanceStatus`: `checkIn`/`overtimeIn` → in (0), `checkOut`/`overTimeOut` → out (1), break/undefined → 2 (workflow decides earliest-in/last-out).
- Category: major type 5 with an employee number and an authenticated/attendance status → `access`; `authenticationFailed` → `alarm`; otherwise config map or `system`.
- `event_hash = sha256(device_id | event_time | employee_no | major | minor | serial | door | card)` is unique. Duplicates are acknowledged but never re-applied to attendance.
- `employeeNoString` maps to the ERP `employee_id` directly when numeric (the same invariant as ZKTeco PIN). Non-numeric values fall back to `erp_employees.emp_id`.
- Attendance is written **only** when the device is approved and has a sector (`AttendanceDeviceRegistryService::approve`). Unregistered/pending devices still store events for audit.
- **Out-only punches are promoted, not dropped.** `mergeDailySpanRequest()` used to return without saving when an out-direction punch had no existing row. Hikvision terminals routinely report the first punch of the day as a check-out, so the whole day stayed invisible. The first Hikvision punch is now written as `requested_in_time` and logged as `hikvision.out_only_promoted_to_in`. ZKTeco keeps its own out-only rule; the promotion is Hikvision-only.
- **Rejections are logged, never silent.** Every gate that stops an event from reaching attendance logs `hikvision.event_skipped` with a reason (`no_event_time`, `no_employee`, `not_access`, `device_not_approved`). A stored event is not a punch: it must pass all three gates (category `access`, a resolved employee id, an approved device with a sector).

Attendance goes through `AttendanceRequestWorkflowService::recordVendorAccessEvent()` with `device_type='hikvision'`, `request_type='hikvision_daily_span'`. A day with punches from both vendors becomes `device_type='mixed'`. The unique `(employee_id, request_date)` row is preserved.

Every rejection is logged as `hikvision.event_skipped` with a `reason` (`no_event_time`, `no_employee`, `not_access`, `device_not_approved`). An access-major event missing its employee number reports `no_employee` first, because that is the actionable fact.

### 4.1 Event pull (second transport)

Push is not the only source. The terminal stores its own access-event log, and the platform can read it over the command channel:

```
POST /ISAPI/AccessControl/AcsEvent?format=json
```

`hikvision:pull-events` queues that command; the device answers in `CommandResult` with
`AcsEvent.InfoList[]`, each item carrying `major`, `minor`, `time`, `employeeNoString`, `cardNo`,
`doorNo`, `serialNo`, `currentVerifyMode`, `attendanceStatus`.

- `HikvisionPersonIngestionService::ingestAcsEvent()` maps each item onto the **same** payload shape
  the push path produces, then calls the same `ingestPayload()`. One normaliser, one attendance
  gate, so push and pull cannot disagree.
- Cursor: `hikvision_devices.settings.last_event_pull_at` minus a 5-minute overlap. Overlap is
  harmless because `event_hash` is unique.
- Pagination: `responseStatusStrg = MORE` queues the next page at
  `searchResultPosition + numOfMatches`, capped by `hikvision.events.pull_max_pages`.
- Scheduled every 5 minutes (`hikvision.events.pull_interval_minutes`), gated on
  `hikvision.events.pull_enabled` — config defaults, no `.env` needed.
- Manual: `php artisan hikvision:pull-events --device=<id> --days=1`, or the **Pull events** button
  on the diagnostics panel. `--pretend` prints the window without queueing.

This is the recovery path: it works when push is broken, and it can read punches already stored on
the device.

## 5. Command channel

The device polls `CommandRequest`. The response is:

```json
{
  "status": 200,
  "code": "0x00000000",
  "errorMsg": "Succeeded.",
  "commandNum": 1,
  "commandList": [
    {
      "UUID": "...",
      "URL": "PUT /ISAPI/AccessControl/UserInfo/SetUp?format=json",
      "dataFormat": "jsonData",
      "data": "<base64 JSON>"
    }
  ]
}
```

`HikvisionCommandBuilder` covers the operations used by user sync:

| Action | ISAPI command |
|---|---|
| Create person | `POST /ISAPI/AccessControl/UserInfo/Record?format=json` |
| Update person | `PUT /ISAPI/AccessControl/UserInfo/Modify?format=json` |
| Create **or replace** person | `PUT /ISAPI/AccessControl/UserInfo/SetUp?format=json` |
| Delete person | `PUT /ISAPI/AccessControl/UserInfo/Delete?format=json` |
| Card upsert / delete | `PUT /ISAPI/AccessControl/CardInfo/SetUp|Delete?format=json` |
| Fingerprint push / delete | `POST /ISAPI/AccessControl/FingerPrint/SetUp`, `PUT /ISAPI/AccessControl/FingerPrint/Delete` |
| Fingerprint pull | `POST /ISAPI/AccessControl/FingerPrintUpload` |
| Face push | `PUT /ISAPI/Intelligent/FDLib/FDSetUp?format=json` (`boundaryData`: `faceURL` JSON + `img` JPEG) |
| Person / card search | `POST /ISAPI/AccessControl/UserInfo/Search`, `POST /ISAPI/AccessControl/CardInfo/Search` |
| Face search | `POST /ISAPI/Intelligent/FDLib/FDSearch` |
| Event sweep | `POST /ISAPI/AccessControl/AcsEvent` |

### Why user sync uses Record → Modify, not SetUp

`SetUp` is documented as "creates the person or replaces it entirely, **not every firmware has it**". When a firmware
does not honour it as a replace, a rename on an employee the terminal already holds silently does nothing — the user
keeps the old name on the device while the command is acknowledged as successful.

The portable upsert, from Hikvision's own integration guidance, is **`Record`, and on `statusCode` 6 /
`…AlreadyExist` retry with `Modify`**. `HikvisionCommandQueue::queueUserSync()` therefore enqueues `Record`, and
`applyResults()` converts an "already exists" rejection into a `Modify` (skipped if one is already open, so a
redelivered ack cannot stack duplicates). `SetUp` remains available but is no longer used for renames.

Commands are stored in `hikvision_device_commands` (`pending → sent → acked/failed`, 20 per poll, UUID idempotency, TTL expiry). `CommandResult` updates the row and feeds person/card/face/fingerprint results back into `HikvisionPersonIngestionService`.

> **Note:** `command_data` is **base64-encoded** JSON (`HikvisionCommandBuilder::jsonCommand`). Decode it before
> reading: `json_decode(base64_decode($command->command_data, true), true)`. Reading it as raw JSON silently yields
> `null` — that bug previously stopped an acked setup from recording the name that was sent.

### The face round trip (harvest → push)

A face is a **photo**, not a device-bound template, so it can move between terminals. The round trip is:

1. `POST /ISAPI/Intelligent/FDLib/FDSearch?format=json` with
   `{searchResultPosition, maxResults, faceLibType, FDID, FPID}` at the top level.
2. The reply is `{responseStatusStrg, numOfMatches, MatchList[]}`. **Each `MatchList` entry carries `FPID` and
   `faceURL` — a URL, not image bytes.** Older firmware may also inline `faceData`; some wrap the list in an
   `FDSearchResult` object. All three shapes are handled.
3. If only a URL came back, the picture must be **downloaded** (`GET <faceURL>` with the same digest auth) before it
   can be stored. **This app cannot do that yet**: it is push-only and does not store a reachable device address, so
   a URL-only reply is recorded as `face-url-only` and skipped rather than silently dropped.
4. Push with `FaceDataRecord` (first face) or `FDModify` (replace). Re-uploading for an `FPID` that already has a
   face fails with `deviceUserAlreadyExistFace`; `FDModify` is the correct path. The queue chooses it **per
   device**: once a `face_setup` for that employee on that terminal is `acked`, the next push uses
   `FDModify`. This is not a generic "already exists" retry like the person path's `applyResults()` — a
   face_setup that never landed is still retried as a create.

The harvest reply for the last face search is recorded on the command row as
`face harvest: captured N; skipped: <reasons>`, so a harvest captured nothing is visible in the diagnostics
inspector instead of looking successful.

**A third origin: captured on the operator's PC.** Since the only thing a Hikvision terminal needs is a JPEG, a
face can also be photographed with a webcam in the app and pushed with the same `FaceDataRecord`/`FDModify`
path — no harvest, no `faceURL`, no outbound access. The image is stored in `device_user_templates` with
`source_device_id` set to the terminal the operator chose, so the panel names the intended model instead of
saying `captured in app`. Only Hikvision is a valid target: the ZKTeco face encoding is device-bound, so a
JPEG is refused for a ZKTeco-only run. See `DEVICE_USER_SYNC.md` §4.3b.

**Targeting is same-model, and the operator chooses it.** A JPEG is portable between terminals, but not
between firmware families — the same file that enrols on a `DS-K1T343EFWX` can fail silently elsewhere. The
capture dialog therefore asks which terminal the face is for, filters the run to terminals of that model
using `BiometricTemplatePropagationService::modelOfDevice()` (the rule the harvest path already applies),
shows how many terminals it will reach, and names those skipped for a model mismatch. When several models
are in scope the dialog refuses to guess. A capture that fans out to every approved Hikvision terminal is
the pre-fix behaviour and is now a defect.

**Unknown model: the chosen terminal only.** `modelOfDevice()` is null when neither
`new_attendance_devices.model` nor the registry's `hikvision_devices.model` is set, which is the case for
the production units. A strict same-model rule then matched nothing, so the dialog reported
`0 terminal(s)` and every capture was refused — a dead end, not a safety win. The rule is now: an unknown
model sends to **exactly the terminal the operator chose** (a single explicit target, not a fan-out) and
to **no peers**, because an unknown model is not evidence of compatibility. The dialog says so, and the
notification explains that setting the model is what enables same-model peers. The fix is data, not code:
populate the model and peers start receiving captures again.

**Filling that model in is a UI workflow now.** The registration path exists because `device_info` is not
guaranteed to be answered — the app is push-only, so a terminal that never replies leaves its model empty
forever. **Register device models** on Device User Sync opens a dialog that multi-selects terminals of one
vendor and assigns a model from the `device_models` catalogue, with a nested dialog to add a missing model.
Assignment writes both rows, records provenance (`model_source`, `model_registered_at`, `model_registered_by`)
and refuses to cross vendors. Once a terminal has a model, its captures group normally. See
`DEVICE_USER_SYNC.md` §4.0a. A `device_info` reply that contradicts a manual model is logged as
`hikvision.model_mismatch` rather than silently regrouping the terminal.

**The fan-out is a checkbox, not an assumption.** The dialog carries a checkbox — *"Send to all N
terminal(s) of the same model in one go"*, ticked by default — which is what decides whether one terminal
or every same-model terminal receives the face. Unticked means "this terminal only", and that choice is
honoured even when the model is unknown. The checkbox is disabled (with a reason) when the terminal
reports no model, because there is nothing to fan out to safely. The value is passed to
`saveCapturedFace(..., bool $allPeers)` and re-evaluated server-side by `faceCaptureTargets()`; the
browser's checkbox is never trusted on its own.

**What is implemented, and what is still unproven** — do not conflate the two:

| Area | State |
|---|---|
| Face push from a stored JPEG (`FDSetUp`, then `FDModify` once accepted) | Implemented, unit-tested, **awaiting a hardware confirmation** |
| Webcam capture → template → same-model fan-out | Implemented, unit-tested, awaiting operator verification on a real terminal |
| Face harvest when the reply inlines `faceData` | Implemented |
| Face harvest when the reply is `faceURL` only | **Not implemented** — the app is push-only, so it records `face-url-only` instead of downloading. A stored template still reaches siblings: incremental sync is credential-aware (see `DEVICE_USER_SYNC.md` §4), so a held user whose face was never acked is re-queued instead of skipped |
| Fingerprint portability between units | **Unproven** — needs the hardware test described below |
| Access levels / zones | Not modelled in either integration |

### Fingerprints: an occupied slot must be cleared before it is written

`POST /ISAPI/AccessControl/FingerPrint/SetUp` with `deleteFingerPrint: false` is rejected when that
`fingerPrintID` already holds a template on the target unit. Two things follow:

1. The template travels **inline** in the `FingerPrintUpload` reply (`fingerData`), so unlike a face there is no
   image to download — the whole harvest → push path works in a push-only deployment.
2. A rejection carrying an already-exists code must be followed by
   `PUT /ISAPI/AccessControl/FingerPrint/Delete` and then the same `SetUp`. `HikvisionCommandQueue`
   enqueues both, delete first, reusing the `fingerData` from the command it already sent.

> Before that branch existed, a rejected fingerprint fell into the generic person-conflict handler, which
> reads `UserInfo.name` — a field a fingerprint payload does not contain. It found nothing and returned, so the
> command was marked failed and **nothing was ever retried**. A fingerprint that failed once could never land.

**Portability is still unproven.** Hikvision does not document `fingerData` as transferable between units, and
behaviour varies by firmware. The delete-then-set path removes one known rejection cause; it does not prove the
blob is usable on the peer. Confirm with a hardware test (harvest on unit A, push to same-model B, verify a
finger on B) before claiming it works.

The HTTP method for each command comes from the vendor demo dictionary (`CommonCmdDictionary` in `HikAccessPushDemo`): `FingerPrint/SetUp` is **POST**, `FingerPrint/Delete` is **PUT**, and `FDLib/FDSetUp` is **PUT** with `boundaryData` (`faceURL` JSON + `img` JPEG).

## 6. Data model

| Table | Purpose |
|---|---|
| `hikvision_devices` | Vendor profile + auth state (`device_id`, salt, iterations, challenge, credentials, heartbeat). |
| `hikvision_raw_logs` | Raw-first request journal, encrypted at rest, purgeable. |
| `hikvision_device_users` | Per-device person snapshot (`employee_no`, card, password, face, fingerprints). |
| `hikvision_access_events` | Normalized events (`event_hash` unique, category, in/out, payload). |
| `hikvision_device_commands` | Outbox/poll/ack queue. |
| `device_user_templates` | Vendor-neutral credential store used for fan-out. |
| `device_user_sync_states` | Per-employee/per-device sync matrix shown in the UI. |

No existing ZKTeco table is altered.

## 7. Operations

Environment (`.env`, never commit it):

```
HIKVISION_PUSH_ENABLED=true
HIKVISION_PUSH_PREFIX=iot
HIKVISION_PUSH_USERNAME=admin
# Optional override. Leave empty/absent to use the code default configured for the terminal.
HIKVISION_PUSH_PASSWORD=
# Must be true for HIKVISION_PUSH_PASSWORD to override the code default.
HIKVISION_PUSH_ALLOW_ENV_OVERRIDE=false
HIKVISION_PUSH_ITERATIONS=500
# HTTP payload encryption is disabled in config/hikvision.php for commissioning.
HIKVISION_LOCK_SECONDS=60
HIKVISION_PUSH_ALLOW_UNAUTHENTICATED=false
HIKVISION_PROTOCOL_VERSION=2.0
HIKVISION_PUSH_TIMEZONE=Asia/Dhaka
HIKVISION_COMMAND_INTERVAL=5
HIKVISION_ERROR_DELAY=30
HIKVISION_COMMAND_TTL=30
HIKVISION_RAW_LOG_ENCRYPT=true
HIKVISION_RAW_LOG_PURGE=true
HIKVISION_RAW_LOG_RETENTION_DAYS=30
HIKVISION_PRUNE_ENABLED=true
HIKVISION_PRUNE_AT=03:30
HIKVISION_PUSH_ALLOWED_IPS=
HIKVISION_MAX_PAYLOAD_BYTES=8388608
DEVICE_USER_SYNC_ENABLED=true
DEVICE_USER_SYNC_FANOUT=true
DEVICE_USER_SYNC_MAX_TARGETS=50
DEVICE_USER_SYNC_NORMALIZE_CARDS=true
```

**No `.env` value is required for the event pull or the attendance repair.** Both are config
defaults in `config/hikvision.php`, so a GitHub push activates them after the updater rebuilds the
config cache:

| Config key | Default | Purpose |
|---|---|---|
| `events.pull_enabled` | `true` | Schedule `hikvision:pull-events` |
| `events.pull_interval_minutes` | `5` | Pull cadence |
| `events.pull_days` | `1` | Default window when no cursor exists |
| `events.pull_overlap_minutes` | `5` | Overlap that absorbs clock skew |
| `events.pull_max_pages` | `10` | Pagination cap |
| `attendance_repair.enabled` | `true` | Schedule `hikvision:repair-attendance-requests` |
| `attendance_repair.days` | `14` | Repair window |
| `attendance_repair.clamp_receive_time` | `true` | Shift an ahead-of-receive clock back |
| `raw_logs.skip_endpoints` | `['CommandRequest']` | Do not journal the heartbeat |

`HIKVISION_PUSH_PREFIX` defaults to `iot`; the CSRF exception list in `bootstrap/app.php` contains `iot/*` and `hikvision/*`. If you change the prefix, update that list too.

Readiness:

```bash
# Inside the api container (or via docker compose exec)
php artisan hikvision:readiness
php artisan hikvision:readiness --json
php artisan hikvision:push-key --show
curl -s http://127.0.0.1:8111/iot/health
```

`hikvision:readiness` checks tables, migrations, routes, the platform password, and the prune schedule, then prints the exact next step. It exits non-zero until the integration is operational.

If the terminal still returns `401 Invalid SessionID` after the key matches, force every stored device row back to the configured username/password and clear challenges and locks:

```bash
docker compose -p attendance exec -T api php artisan hikvision:reset-credentials
```

Data migrations are one-shot: changing the default password in `config/hikvision.php` does not update rows that were already migrated. Add a new data migration, or run `hikvision:reset-credentials` after the code is live.

No new `.env` value is required for the PushSDK key. When `HIKVISION_PUSH_PASSWORD` is absent or empty, the seed key is the code default in `config/hikvision.php`. Existing device rows are authoritative for login; the configured key seeds a new row. `hikvision:push-key --show` prints the seed key; the diagnostics panel shows whether existing rows carry the code default. Set `HIKVISION_PUSH_PASSWORD` and `HIKVISION_PUSH_ALLOW_ENV_OVERRIDE=true` only when you want an independently rotatable seed override.

Commands:

```bash
php artisan hikvision:prune
php artisan hikvision:pull-events --pretend --days=1
php artisan hikvision:pull-events --days=1
php artisan hikvision:repair-attendance-requests --pretend --days=14
php artisan devices:sync-users --employee=1042 --all-approved
php artisan devices:sync-users --employee=1042 --device=3,4 --dry-run
```

`hikvision:prune` is scheduled daily at `03:30` when enabled. `hikvision:pull-events` runs every 5
minutes (`hikvision.events.pull_interval_minutes`). `hikvision:repair-attendance-requests` runs every
15 minutes and is merge-only. `devices:sync-users` requires `--employee` and either `--device` or
`--all-approved`.

## 8. Troubleshooting

| Symptom | Check |
|---|---|
| PushSDK Registration Status offline | User Name and Password are filled (both required); server reachable from the device VLAN; `/iot/{DEVID}/.../AuthInfo` returns JSON; firewall/tunnel allows the app port; **Platform Attendance enabled** (local T&A disables it on V4.48.0); reload/reboot the terminal page. |
| Terminal page says Offline but panel shows registered | The page status is stale or platform attendance mode is off; the server row's `Last seen` and recent `Login`/`CommandRequest` rows are authoritative. |
| Repeated AuthInfo/Login, no CommandRequest | Login is accepted but the device is not using the new challenge (HTTP/2 lowercases `My-Custom-Challenge`) or is rejecting encrypted responses. Check the recent-request Content-Type (`application/json` vs `application/octet-stream`). If it persists, use a direct non-Cloudflare HTTP endpoint so the header case is preserved. |
| Registered but no access events | Enable Platform Attendance and Event upload; confirm the device's attendance mode; check the parsed access events table. |
| 401 `Invalid SessionID` | Device Password equals `hikvision:push-key --show`; User Name matches `HIKVISION_PUSH_USERNAME`; challenge not expired (network stalls > 15s force a new AuthInfo/Login). If it persists, run `php artisan hikvision:reset-credentials`. |
| Event stored, no attendance | Read `hikvision_access_events.skip_reason` for the row (the diagnostics panel now shows it, plus a last-24h breakdown). `device_not_approved` means the attendance row is missing, not approved, or has no sector. `no_employee` means the terminal number matched no ERP id, PIN, or employee code. `php artisan hikvision:doctor --device=<DEVID>` prints every gate at once. |
| Attendance shows only a check-in, never an out | The out punch was discarded because no row existed yet (fixed: the first Hikvision punch is now promoted to `requested_in_time`). Run `php artisan hikvision:repair-attendance-requests --force --days=14` to rebuild in/out from stored events. |
| Register Users list empty for a Hikvision device | The row is written at queue time with status `pending`. If it is still empty, no sync was queued for that device. If a row sits at `pending`, the device never acked the `user_setup` - check `hikvision_device_commands` for that employee. |
| 413/403 | Payload above `HIKVISION_MAX_PAYLOAD_BYTES` or source IP outside `HIKVISION_PUSH_ALLOWED_IPS`. |
| Face push rejected | `boundaryData` must contain `faceURL` JSON and `img` JPEG; the face library must be `blackFD`, `FDID=1`. |
| Duplicate punches | `event_hash` should absorb retries; if serial/door differ per retry, the events are distinct and the workflow keeps the earliest in/last out. |
| Login storm (AuthInfo/Login every few seconds) | The device re-authenticates whenever it does not receive the next `My-Custom-Challenge`. Check that the Cloudflare Response Header Transform Rule applies to **every** `/iot/*` response, not only Login. Also confirm a rejected request returns a 401 JSON envelope, not a 500 page (fixed in `34d5f69`). Measure: `SELECT endpoint, count(*) FROM hikvision_raw_logs WHERE created_at > now() - interval '10 minutes' GROUP BY endpoint;` |
| Punches land on the wrong day | The terminal clock is off. The receive-time clamp only shifts events **ahead** of the receive day; a clock **behind** is not rewritten, because that would invent attendance. Enable NTP on the terminal and set timezone GMT+06:00. |
| Access events with no employee number | The user is not enrolled on the terminal, or authentication failed. Access-major events (`5/21`, `5/22`) with an empty `employeeNoString` are the signature. Enrol the person locally with Employee No. exactly matching the ERP id (or their PIN), and push the roster from Device User Sync. |
| Device deleted from Attendance Devices, then re-registered: 0 users and no attendance | The registry row is soft-deleted and restored with the same id on first contact, and `register()` always rewrites the device link. If a database still carries a pre-fix dangling pointer, run `php artisan attendance:repair-device-links` (dry-run first). `php artisan hikvision:doctor --device=<DEVID>` reports the pointer, the approval gate, the roster count, and the outbox in one screen. |
| A punch appears under the wrong employee | A terminal-local number was treated as an ERP id by older builds. Resolution now requires a real `erp_employee_id`, then `pin`, then `emp_id`, then the device roster; `mapping_source` on the event shows which one matched. Re-enrol the user with the correct number. |
| Bulk sync leaves most users unenrolled | Check the Device User Sync page's pending/failed counters (pending is the live backlog, failed is the last 24h). Commands expire after `HIKVISION_COMMAND_TTL`; a full roster needs the default 50-per-poll limit and a 120-minute TTL. Re-running the sync only queues users the device has not acknowledged. |
| A ZKTeco terminal opened the day, Hikvision shows the out, but the day row still has no out | The Hikvision repair now also scans ZKTeco-owned rows that carry Hikvision evidence (and marks them `mixed` so the ZKTeco repair stops recomputing them from ZKTeco-only data). It runs every 15 minutes: `php artisan hikvision:repair-attendance-requests --force --days=14`. |
| Gate says `rejected_time` | The terminal's stamp is ahead of the receive instant by more than `ZKTECO_CLAMP_FUTURE_EVENT_SECONDS` (default 120). Receive time stays authoritative: the stamp is not trusted, and day shifts are corrected by the same rule as ZKTeco. The stored event is picked up by `hikvision:repair-attendance-requests` on its next 15-minute run, so the day row is rebuilt once the stamp is no longer in the future. Fix the terminal clock (NTP, GMT+06:00) to remove the latency. |
| Gate says `write_failed` | The attendance write threw after the event was stored; the exception is in the log as `hikvision.attendance_write_failed`. The scheduled repair rebuilds in/out from the stored event. |
| No events at all, but the device is polling | Run `php artisan hikvision:pull-events --days=1`. The pull reads the device's own log over the command channel and works when push does not. If `InfoList` is empty, the terminal never recorded the punch. |
| Panel shows `purged` and Inspect is empty | `HIKVISION_RAW_LOG_PURGE=true` nulls the body after ingest. Set it to `false` temporarily to inspect, or read `hikvision_access_events.payload`. |

## 9. Security notes

- The device ingress verifies the PushSDK password/signature; it does **not** repeat the ZKTeco ingress posture (the legacy `/iclock/*` routes have no token verification).
- Existing device rows are authoritative for login; the configured seed key (code default, or `HIKVISION_PUSH_PASSWORD` when `HIKVISION_PUSH_ALLOW_ENV_OVERRIDE=true`) only fills a new row. A stale env value or config cache cannot override an already-registered terminal. The diagnostics panel's **Apply PushSDK fix** writes the code default to every row. An empty `HIKVISION_PUSH_PASSWORD` does **not** open the endpoints. Unauthenticated mode exists only when `HIKVISION_PUSH_ALLOW_UNAUTHENTICATED=true` is set explicitly for an isolated setup.
- The code default is a credential committed to the repository. Keep the repository private; to rotate independently, set both `HIKVISION_PUSH_PASSWORD` and `HIKVISION_PUSH_ALLOW_ENV_OVERRIDE=true`.
- Raw payloads contain biometric data. Keep `HIKVISION_RAW_LOG_ENCRYPT=true`, purge bodies after ingest, and retain logs only as long as needed.
- Prefer HTTPS on the platform address; the device supports both HTTP and HTTPS.
- Rotate the platform key (`HIKVISION_PUSH_PASSWORD` or the code default) and the device Password together, then re-register the device.

## 10. Manual acceptance checklist

These are operator checks, not automated feature tests:

1. Configure PushSDK; confirm Registration Status = Online and a `hikvision_devices` row appears as `pending`.
2. Approve the device on **Attendance Devices** and assign a sector.
3. **Enable NTP on the terminal** and confirm the timezone is GMT+06:00. A drifting clock parks punches on the wrong day and the clamp will not rewrite a past punch.
4. Enroll one person on the terminal; verify `hikvision_device_users` and `device_user_templates`.
5. Punch once; verify `hikvision_access_events` and a `hikvision_daily_span` row in `new_attendance_requests`.
6. Run `php artisan hikvision:pull-events --days=1`; confirm an `acs_event` command reaches `acked` and the same punch is not duplicated.
7. Queue a user sync from **Device User Sync**; confirm `hikvision_device_commands` moves `pending → acked` and the person appears on the terminal.
8. Punch the same person on a ZKTeco terminal the same day; confirm the row becomes `device_type='mixed'` and no duplicate day row is created.
9. Confirm the login storm is absent: AuthInfo/Login should be rare, not one per poll.

## 11. Production deployment

> **Historical.** This section describes the retired `zkteco_deployment` bundle and its `updater`
> container. The current deployment is the fleet package in [`../../deploy/`](../../deploy/README.md):
> images are rebuilt from the git sha and `deploy/docker-entrypoint.sh` handles the boot sequence, so
> there is no in-container updater and no `composer install` on a running stack.

The retired production bundle (`zkteco_deployment`) ran an `updater` container that polled `origin/main` every `ZKTECO_AUTO_UPDATE_INTERVAL` seconds. On a new commit it:

1. rsyncs the application tree (excluding `.env`, `storage`, `vendor`, built assets),
2. runs `composer install` only when `composer.lock` changes (this feature adds no dependency),
3. rebuilds Vite assets and republishes Livewire assets,
4. runs `php artisan migrate --force`,
5. clears and rebuilds config/route/view caches and the storage link,
6. restarts the queue worker and checks `/login`.

What this means for the Hikvision change:

- **Automatic:** code, Blade/JS assets, migrations, route/config/view caches. The Hikvision migrations run without manual SQL, including the credential/lock reset migration.
- **Seeding:** no new permission or role is introduced, so no seeding step is required. If the pipeline runs `db:seed --force`, it is idempotent for this change.
- **Scheduler:** `schedule:work` spawns a fresh `php artisan schedule:run` process every minute, so the new `hikvision:prune` task is picked up after the code sync without recreating the scheduler container. `hikvision:readiness` confirms the schedule is registered.
- **Nginx/tunnel:** `/iot/*` uses the default Laravel `location /` and works through the existing Cloudflare Tunnel or the published web port. No new port or DNS record is required. If devices connect directly, expose the web port (`8095` by default) to the device VLAN.

### PushSDK key: no env change required

The server is ready to communicate as soon as the updater applies `main` and rebuilds the config cache. No new `.env` value is required:

- If `HIKVISION_PUSH_PASSWORD` is absent or empty, the code default in `config/hikvision.php` is used (it matches the terminal Password).
- Retrieve it on the production PC:

```bat
docker compose -p attendance exec -T api php artisan hikvision:push-key --show
```

- Enter that exact value as the terminal's **Password** (User Name: `admin`).
- If you later set `HIKVISION_PUSH_PASSWORD` (an independent override), update the terminal to the same value and recreate the containers that read `.env`:

```bash
# from the repository root
docker compose -f deploy/docker-compose.yml -f deploy/docker-compose.fleet.yml \
  --env-file deploy/.env -p attendance up -d --force-recreate api queue scheduler web
```

Nothing rewrites `.env` at runtime; the code default lives in the config and changes only if the
config default or `HIKVISION_PUSH_PASSWORD` changes.

### Shared URL with ZKTeco ADMS

The production Cloudflare Tunnel publishes **`attendance.ciphercall.dev`** to the whole Docker web service (`http://127.0.0.1:8111`), not just `/iclock/*`. Hikvision reuses the same hostname:

- ZKTeco ADMS: `https://attendance.ciphercall.dev/iclock/*`
- Hikvision PushSDK: `https://attendance.ciphercall.dev/iot/{DEVID}/global/0-global/model/service/operate/PUSH/*`
- Health: `https://attendance.ciphercall.dev/iot/health`

No new tunnel, DNS record, port or certificate is needed. `APP_URL` must stay `https://attendance.ciphercall.dev` (the deployment env script already sets it).

### Device configuration

On the terminal: **System Maintenance → System Management → Network → Device Access → PushSDK**

| Field | Production value |
|---|---|
| Enable | On |
| Protocol | HTTPS |
| Server IP Address | `attendance.ciphercall.dev` (hostname) |
| HTTPS Port | `443` |
| WebSockets Port | `443` |
| User Name | `admin` (or `HIKVISION_PUSH_USERNAME`) |
| Password | `php artisan hikvision:push-key --show` (or `HIKVISION_PUSH_PASSWORD` when overridden) |

No Device ID field: the terminal serial is sent automatically as `{DEVID}`. Save, refresh, and confirm **Registration Status = Online**.

If the `Server IP Address` field rejects a hostname, the firmware UI is IP-only. The OTAP endpoint still supports a hostname, so the fallback is the device's own ISAPI configuration:

```http
PUT /ISAPI/System/Network/PUSHCfg?format=json
```

```json
{
  "enabled": true,
  "addressingFormatType": "hostname",
  "hostName": "attendance.ciphercall.dev",
  "protocolType": "https",
  "httpsPortNo": 443,
  "username": "admin",
  "password": "<HIKVISION_PUSH_PASSWORD>",
  "httpsCertificateEnabled": true
}
```

If the UI and the ISAPI endpoint both refuse a hostname, the tunnel cannot be addressed by an IP: a Cloudflare Tunnel has no dedicated inbound IP. In that case publish the app on a direct public IP/port or a Cloudflare Spectrum IP and use that address for the Hikvision terminal.

The terminal must resolve DNS, have a correct clock/NTP, and trust the public Cloudflare certificate. If an old CA bundle rejects the certificate, update the firmware/CA store; disabling certificate validation is not recommended.

### Cloudflare check

```bash
curl -s https://attendance.ciphercall.dev/iot/health
```

Expected: `{"status":"ok","hikvision_push":true}`.

If Cloudflare returns `403`, `1020`, or a challenge HTML page, add a WAF/bot skip rule for `/iot/*` on that hostname (the working `/iclock/*` path is the reference). Then use the PushSDK **Test** button again.

### Verify after the deploy

```bash
docker compose -p attendance exec -T api php artisan hikvision:readiness
docker compose -p attendance exec -T api php artisan migrate:status | grep 2026_11_11
curl -s https://<production-host>/iot/health
```

Expected: readiness exit code `0`, both `2026_11_11_*` migrations `Ran`, and `{"status":"ok","hikvision_push":true}`.

If the updater rolls back (migration or health failure), the code returns to the previous commit; the `.env` change is harmless and can stay for the retry.

### What the operator must do, in order

1. Push/merge the app change to `main` (done by this task).
2. Wait for the updater cycle (or run `CHECK-UPDATER.bat` until `applied ... ok`).
3. Get the key: `php artisan hikvision:push-key --show` inside the api container.
4. Configure the terminal PushSDK tab: HTTPS, `attendance.ciphercall.dev`, port `443`, User Name `admin`, Password = that key.
5. Approve the pending Hikvision device on **Attendance Devices** and assign its sector.
6. Run `hikvision:readiness` and `curl /iot/health`.
7. Enroll/sync one test employee and confirm one punch and one command ACK before rolling out to all users.

## 12. Temporary diagnostics panel

While commissioning, an admin-only page is available at:

```text
/machines-attendance/hikvision-diagnostics
```

It requires `attendance.devices.view` and shows:

- runtime vs config-file password previews and whether the config cache is stale
- readiness checks for tables, routes, migrations, key and prune schedule
- Hikvision device rows with PushSDK status, attendance-device approval/sector, user count, last seen, login attempts/lock and password presence
- the five `2026_11_11_*` migrations and whether each has run
- recent raw PushSDK requests, parsed access events (category, employee mapping, in/out) and 24-hour counts
- **Apply PushSDK fix**: clears the config cache and OPcache, writes the code default key (`HikPushKey2026`) to every device row and clears login locks. Existing rows are authoritative for login. Migration `000005` also forces the same value on the next updater cycle. A confirmation checkbox is required.

The panel is temporary. After the terminal is online and approved, remove it: delete the Livewire component/view, the `machines.hikvision-diagnostics` route, the navigation entry, and this section. Search for `HikvisionDiagnosticsPage` and `hikvision-diagnostics` to find every reference.
