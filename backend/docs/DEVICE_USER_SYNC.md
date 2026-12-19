# Cross-Device User Sync

Last updated: November 29, 2026

This document describes how one employee record is projected onto every integrated attendance device (ZKTeco SenseFace and Hikvision DS-K1T343) and what can and cannot be synchronized.

## 1. Identity

- The canonical employee key is the ERP `employee_id`.
- ZKTeco uses it as the device **PIN** (`zkteco_device_users.pin`).
- Hikvision uses it as **`employeeNoString`** (`hikvision_device_users.employee_no`).
- Both vendors therefore resolve the same punch to the same `new_attendance_requests.employee_id`.
- Non-numeric Hikvision enrolment IDs fall back to `erp_employees.emp_id`; new sync always writes the numeric employee id.

## 2. Capability matrix

| Credential | Cross-vendor | Same-vendor fan-out | Reason |
|---|---|---|---|
| PIN / employee number | Yes | Yes | Both accept the ERP employee id. |
| Card number | Yes | Yes | Passed as a digit string; verify Wiegand/Mifare compatibility per card type. |
| Keypad password | Yes | Yes | Only when a password exists; never generated automatically. |
| Face | **No** | Yes | ZKTeco stores a vendor template; Hikvision stores a face picture/template. No public converter exists. |
| Fingerprint | **No** | Yes | Proprietary template encodings. Each vendor requires a physical enrolment. |
| Access zones / levels | No | No | Neither integration models zones or access levels. |

The **Device User Sync** page displays this matrix and the per-device state so operators can see which credential still needs physical enrolment.

## 3. Storage

### `device_user_templates`

Canonical, vendor-scoped credential store:

- `employee_id`, `vendor` (`zkteco|hikvision`), `credential_type` (`pin|card|password|face|fingerprint`), `finger_id`.
- `template`, `template_format`, `template_hash` (sha256), `source_device_id`, `captured_at`.
- Unique `(employee_id, vendor, credential_type, finger_id)` ensures idempotent re-imports.
- `template_hash` is the change detector: the same template from a subsequent device query does not trigger another fan-out.

### `device_user_sync_states`

Per-employee/per-device *queue-time* finish line. It is optimistic: it records that a command was queued, not that the terminal accepted it. The page therefore treats it as a fallback hint and derives the real status from the command rows (see §4.1).

- `pin_synced_at`, `card_synced_at`, `password_synced_at`, `face_synced_at`, `fingerprint_synced_at`.
- `last_status` (`pending|queued|failed|unsupported`), `last_error`, `last_attempted_at`.
- Unique `(employee_id, attendance_device_id)`.

### `new_attendance_devices.model`

Same-model biometric propagation needs the device model, not just the vendor. The column is nullable; a device
enrolled before it existed has no model, and propagation then falls back to same-vendor only instead of guessing.

### 4.0a Registering a model by hand (the catalogue)

Some terminals never answer `GET /ISAPI/System/deviceInfo`, so `recordDeviceInfo()` never runs and the model
stays empty — which silently disables same-model fan-out for that terminal. The **Device User Sync** page
therefore carries a manual path:

- **Register device models** (in the Biometric condition card) or **Register this terminal's model…** (in the
  capture dialog) opens the registration dialog.
- The dialog lists the in-scope terminals **of one vendor**, with each one's current model, whether it came
  from the terminal (`reported`) or an operator (`manual`), and the last `device_info` command state — so
  "why is this still unknown?" is answerable on the page.
- Terminals are **multi-selected**; one submit assigns the model to all of them.
- The model comes from a **curated catalogue** (`device_models`), not free text. A model that is missing can be
  added from a nested dialog and is then selected for the assignment.

Rules the implementation enforces, because fan-out depends on them:

| Rule | Why |
|---|---|
| A model is **vendor-scoped** | A Hikvision JPEG can never be grouped with a ZKTeco terminal. The dialog only offers the dialog's vendor, and the service re-checks. |
| Assignment writes **both rows** — `new_attendance_devices.model` and `hikvision_devices.model` | The propagation rule reads the attendance row first and falls back to the registry; one without the other is how the filter silently matched nothing. |
| The grouping key is **normalised** (case and whitespace collapsed) | `ds-k1t343efwx` and `DS-K1T343EFWX` must be one group, not two. The catalogue stores the canonical `name` and a `name_key`. |
| Bulk assignment is **idempotent** and reports per device | `updated`, `unchanged`, `wrong_vendor`, `missing` — never a blanket "saved". |
| Provenance is recorded: `model_source`, `model_registered_at`, `model_registered_by` | A manual model may later be contradicted by the terminal; `recordDeviceInfo()` logs `hikvision.model_mismatch` and marks it `reported` rather than regrouping silently. |
| Permission `attendance.devices.manage_model` | The action is hidden without it and refused server-side. |

Registering a model also **switches on same-model harvest propagation** for those terminals — a template
harvested on one terminal is then offered to its peers. That is stated in the dialog, because it is a real
behaviour change, not a cosmetic one.

The capture dialog's **fan-out checkbox** decides whether a capture reaches one terminal or every terminal of
that model; it is disabled for a terminal with no model, and a "this terminal only" choice is always honoured.

## 4. Sync engine

`App\Services\Devices\DeviceUserSyncService`

- `syncEmployee(employeeId, deviceIds)` — queues the employee to every selected **approved** device and records the state.
- `syncEmployeeToDevice(employeeId, AttendanceDevice)` — routes to the vendor adapter.
- `syncEmployees(employeeIds, deviceIds, onPair, options)` — bulk form used by the page and the job. Chunks
  employees by 50 and reports each attempted `(employee, device, queued)` pair through the callback so progress
  can advance. Without `options['force']` each terminal only receives the employees it does not already hold
  (§4.5), and the return value carries `queued`, `failed`, `skipped` and `unreachable_devices` as separate keys.
- `syncAll(onPair, employeeIds)` — every employee against every approved device, incremental (no force).
- `fanOutFromDevice(employeeId, vendor, sourceDeviceId)` — pushes to other approved devices **of the same vendor and sector**, excluding the source. Guarded by an in-request cache to avoid duplicate work.
- `harvestBiometrics(deviceIds, employeeId)` — asks each device for its stored face/fingerprint templates. The
  return value counts **commands queued**, not templates captured: the device answers on its next poll. The captured
  count and the reason for any skip are recorded on the command row (`face harvest: captured N; skipped: …`), visible
  in Hikvision Diagnostics. See [What can and cannot be copied](#what-can-and-cannot-be-copied).
- `verifyOnDevices(deviceIds)` — asks each device to report its user list (no biometrics).
- `recordZktecoImport(ZktecoDeviceUser)` — stores ZKTeco card/password/face/fingerprint templates and triggers ZKTeco→ZKTeco fan-out when the template hash changes.

Adapters implement the small `Adapters\DeviceUserSyncAdapter` contract (`push`, `delete`, `query`,
`requestBiometrics`). Concrete injection is unchanged; the interface documents what a new vendor must provide.

- `Adapters\ZktecoUserSyncAdapter` — wraps `DeviceCommandQueue::queueUserRegistration()` (PIN, card, password, face, fingerprint), `queueUserDeletion()`, `queueUsersQuery()` and `queueBiometricQuery()`.
- `Adapters\HikvisionUserSyncAdapter` — wraps `HikvisionCommandQueue` (ISAPI person/card/face/fingerprint commands), queues a user search after a push only when `hikvision.sync.query_after_push` is enabled (default off — the periodic reconcile searches anyway), and reads biometrics back with `FDSearch` (face JPEG) and `FingerPrintUpload` (templates). It also writes the `hikvision_device_users` row **at queue time** with status `pending`, mirroring ZKTeco, so the Register Users list populates before the device answers; the `user_setup` ack promotes it to `active`.

### 4.1 Status truth — what the page shows

`App\Services\Devices\DeviceUserSyncStatusService` computes the per-employee per-device matrix from the **command
rows**, because those are the only record of what a terminal actually collected:

- ZKTeco: `zkteco_device_commands` (`device_sn` + `pin`), classified by the command body —
  `DATA UPDATE user` → PIN/card/password, `DATA UPDATE biophoto` → face, `DATA UPDATE biodata` → fingerprint.
  `status` and `acknowledged_at` give the state.
- Hikvision: `hikvision_device_commands` (`device_id` + `employee_no`), classified by `command_type` —
  `user_setup` → PIN/password, `card_setup`, `face_setup`, `fingerprint_setup`. `acked_at` and `error` give the state.

Statuses (`App\Support\Devices\DeviceUserSyncStatus`): `not_synced`, `pending`, `sent`, `acked`, `failed`,
`unsupported`. The per-credential status is rolled up per device and per employee: synced only when every device
acked, failed if any failed, `unsupported` when nothing applies. Only the latest row per pair is used. When no
command row exists, the state row's timestamps are used as a legacy fallback, marked as such.

### 4.1a Roster counts: the mirror, and a lower bound

Two different numbers describe a terminal's users:

| Number | Where it comes from | What it means |
|---|---|---|
| **in app** | `zkteco_device_users` / `hikvision_device_users` rows with `status != 'deleted'` | What this app imported or pushed. **Not** what the terminal holds. |
| **highest seen** | `new_attendance_devices.observed_user_high_water` | The most distinct PINs ever parsed from a single accumulated reply. A **lower bound**, never a roster size. |

**The protocol cannot report a terminal's roster size.** The `count` query parameter on a user-table upload
describes one packet of a paginated reply, not the whole table. An earlier revision stored it as
`reported_user_count` and rendered `128 on device (-489)` for a terminal actually holding 1200+ users — wrong in
both magnitude and sign. That column no longer exists; the migration that renamed it also cleared the stored
values, because a packet size is not an observation.

`observed_user_high_water` only ever rises: a smaller reply is one page, not evidence the roster shrank. `null`
means *never observed*, rendered as `roster not observed yet` — never `0`, which would read as an empty device.

There is deliberately **no delta**. Subtracting a lower bound from the mirror is exactly the arithmetic that
produced the misleading `-489`, so the page shows the two facts side by side and lets them speak.

### 4.1b Reconcile is gated on how much of the mirror a reply would remove

`ZktecoDeviceUserImportService::reconcileToPins()` soft-deletes every local PIN absent from a user-table reply. A
truncated reply is indistinguishable from a terminal that genuinely lost those users, so the reply must be shown
to be plausible first:

| Condition | Reconcile | Reason |
|---|---|---|
| parsed `0` | **no** | `empty-reply` |
| mirror `0` | yes | — |
| parsed `< 80%` of mirror | **no** | `implausible-drop` |
| otherwise | yes | — |

The 0.8 ratio is the constant the ERP directory prune already uses, where an 85.8% sweep was the legitimate case.
128 rows against a 617-row mirror is 20.7%, so it is refused.

A skipped reconcile logs `zkteco.roster_reconcile_skipped` with `device_sn`, `parsed`, `mirror` and `reason`, and
leaves every existing row untouched.

**The upload's declared `count` is deliberately not used.** It was the original gate, and it was unsound: a
128-row packet from a 1200-user terminal matches its own declared count exactly, which would have authorised
deleting every user not in that packet. A value whose semantics are unproven cannot gate a destructive operation.

> **Behaviour change.** A reply that would clear more than 20% of the mirror no longer prunes automatically; it
> needs an operator. That is the intended trade: a stale row is recoverable, whereas soft-deleting a live user
> hides them from this page and from orphan review until the roster is re-imported.

### 4.2 Progress

`App\Services\Devices\DeviceUserSyncProgress` mirrors the existing prune-progress system: a single cache record
(`devices.sync.progress`) with weighted stages (`resolve` → `queue_users` → `queue_biometrics` → `fan_out`),
read by `wire:poll.2s` while a run is active.

`App\Jobs\SyncDeviceUsersJob` (`ShouldQueue`) runs one bulk selection. The worker is the Plesk-side one
described in [`PLESK_RUNTIME_RUNBOOK.md`](PLESK_RUNTIME_RUNBOOK.md) — a Laravel Toolkit queue worker or a
per-minute `queue:work --stop-when-empty` scheduled task — so a sync survives a page reload. Failures are
recorded per pair — the job never throws into the queue.

## 4.3 Biometric harvest and propagation

Reading templates back is possible for **both** vendors but to different degrees:

| Vendor | Read-back | Mechanism |
|---|---|---|
| Hikvision | Full: users, face JPEG, fingerprint templates | `FDSearch`, `FingerPrintUpload`, `UserInfo/Search` — all already ingested by `HikvisionPersonIngestionService`. |
| ZKTeco | Users always; biometrics via ADMS query | `queueBiometricQuery()` emits `DATA QUERY tablename=biodata` and `…biophoto`; `ZktecoDeviceUserImportService::ingestBiometricRows()` parses the reply into `device_user_templates`. |

`App\Services\Devices\BiometricTemplatePropagationService` then pushes a harvested template onward:

1. Same **vendor** only — encodings are not convertible in either direction.
2. Same **model** whenever both sides know it (`new_attendance_devices.model`); a device with no model is skipped
   rather than guessed at, because a failed template load is silent.
3. Same sector (or the target has no sector), source device excluded, bounded by `DEVICE_USER_SYNC_MAX_TARGETS`.
4. Only when the template hash changed, so a re-query does not fan out again.

Both vendors feed it. ZKTeco calls it from `ZktecoDeviceUserImportService::propagateBiometrics()` after a biodata/biophoto
import; Hikvision calls it from `HikvisionPersonIngestionService::storeTemplate()` after a face/fingerprint/card hash
change (alongside the credential fan-out). Before that call was added, Hikvision templates were never propagated at
all — the service was ZKTeco-only, which is why same-model Hikvision propagation appeared dead.

The same-model filter reads `new_attendance_devices.model` and falls back to `hikvision_devices.model`, because
Hikvision only ever recorded the model on its own registry row. When a terminal still has no model, the Hikvision
registration path queues a `device_info` command (`GET /ISAPI/System/deviceInfo`) and `recordDeviceInfo()` writes the
reported model to **both** rows. `propagate()` also returns `reasons` (`no-same-model-peer`, `no-peer`,
`source-model-unknown`, `sync-disabled`) so an empty run has a named cause instead of silence.

## 4.3a The Biometric condition panel

The device-user-sync page shows a **Biometric condition** card once employees are selected. It answers, per
employee, three separate questions that were previously indistinguishable:

| Column | Source | Meaning |
|---|---|---|
| Captured | `device_user_templates` | How many face / fingerprint templates we hold, and the `finger_id`s for fingerprints. |
| Source device | `device_user_templates.source_device_id` | Which terminal captured it, and when. |
| Same-model peers | `BiometricTemplatePropagationService::peerTargetsFor()` + `device_user_sync_states` + the device roster | For each eligible peer: `delivered`, `queued`, `failed`, `present no push`, or `no user`. |
| Note | derived | `no biometric captured yet`, or `ZKTeco fingerprint: portable only on same-format firmware`. |

**What the panel deliberately does not claim.** Nothing records that a peer's *stored template* matches the
source, so the panel reports delivery state and roster presence only. A green `delivered` badge means the peer was
sent the user and holds it — not that the template was verified byte-for-byte. Writing "template matched" would be
invented data.

**A failed peer shows what the terminal said.** The reason is taken from the command row's `result_message` or
`error` (the device's own words) in preference to `device_user_sync_states.last_error` (our aggregation, often blank
or generic), and it is rendered as visible text under the badge — a `title` attribute alone is invisible in practice.
For a fingerprint this is what distinguishes "the peer rejected the template" from "the peer never got the user".

**"Similar" is one rule, in one place.** The panel calls
`BiometricTemplatePropagationService::peerTargetsFor()`; it does not re-implement the comparison. Two copies of
this rule drifting apart is exactly how Hikvision propagation stayed dead while the UI looked fine. Devices that
are not eligible are reported with the reason (`vendor-mismatch`, `model-unknown`, `model-mismatch`) rather than
being silently omitted.

**Cost.** Two queries regardless of selection size (templates by `employee_id`, states by `employee_id`), plus one
roster read per listed device. The panel is not built at all when nothing is selected, so the default page view
never touches the 617-employee roster.

When a row shows `no biometric captured yet`, the fix is the **Harvest biometrics** action — and if that reports
`skipped: face-url-only`, the firmware returns a link this push-only app cannot fetch (see below).

## 4.3b Capturing a face from the operator PC

The Biometric condition panel offers **Capture face** per selected employee. The operator's camera is
reached with `getUserMedia` — no plugin, no local agent, nothing to install — and the captured frame is
posted as a JPEG.

- **Hikvision only.** A face is an ordinary JPEG, so it can be written with `FaceDataRecord`/`FDModify`.
  A ZKTeco face is a device-bound template in a different encoding, so the run is refused when no approved
  Hikvision terminal is in scope rather than half-applied.
- **Targets are same-model only.** The dialog asks which terminal the face is for; ticked devices narrow
  the candidates and nothing ticked means every approved Hikvision terminal, but the run then reaches
  only the candidates whose model matches that terminal. A JPEG is not portable between models, so the
  modal shows the reach preview and names any terminal skipped for a model mismatch. With several
  models in scope the operator must choose — the page never guesses. ZKTeco devices are excluded
  structurally, not by a runtime check. The rule itself is `BiometricTemplatePropagationService::
  modelOfDevice()`, the same one the harvest path uses.
- **Re-capture replaces.** `device_user_templates` is keyed on `(employee_id, vendor, credential_type,
  finger_id)`, so a second capture overwrites the photo. The push then uses `FDModify` instead of
  `FDSetUp`, because the terminal answers `deviceUserAlreadyExistFace` to a second create. The choice
  is made per command: a prior `face_setup` for that employee must be `acked` before `face_modify` is
  used, so a first push that never landed is still retried as a create.
- **Provenance** is the chosen terminal: `source_device_id` is now set, so the panel says which model
  the capture was intended for.
- **Nothing from the browser is trusted.** The server re-checks the data-URL prefix, strict base64, the
  `FF D8 FF` JPEG signature and a 200 KB ceiling before storing.
- **An ack is not proof.** A terminal accepting the upload does not mean it can match that face; the
  operator must verify the person actually unlocks a terminal afterwards.

The image is never held in a Livewire public property — a base64 JPEG there would be re-serialised on every
round trip — and the capture modal is `wire:ignore`, because a Livewire morph would replace the `<video>`
element and drop the camera stream.

Camera access requires **HTTPS**. On a plain-HTTP address `navigator.mediaDevices` does not exist, and the
modal says so explicitly instead of reporting "no camera".

## 4.4 Command outbox caps and TTL

A full roster is thousands of commands, so both outboxes are bounded rather than unbounded queues:

| Knob | Default | Effect |
|---|---|---|
| `hikvision.commands.limit` / `max_per_poll` | 50 | Commands handed to a terminal per poll (`HIKVISION_COMMAND_LIMIT`). |
| `hikvision.commands.ttl_minutes` | 120 | A `pending` command older than this expires instead of being delivered late (`HIKVISION_COMMAND_TTL`). |
| `hikvision.commands.max_attempts` | 3 | A command the device never acks is retried this many times, then failed. |
| `hikvision.commands.retention_days` | 7 | Failed command rows are a diagnostic trail, not a ledger (`HIKVISION_COMMAND_RETENTION_DAYS`). |
| `hikvision.sync.query_after_push` | `false` | A search per pushed employee multiplied the outbox by 938 on a full sync; the ten-minute reconcile already reads every device's user list. |
| `hikvision.sync.user_query_limit` | 30 | Users requested per `UserInfo/Search` page. Roster read-back paginates: each reply chains the next page until the terminal reports no more, bounded by the next row. |
| `hikvision.sync.user_search_max_pages` | 50 | Bound on roster read-back pagination, counted in rows walked (pages × page size). A terminal that never reports the end stops here instead of looping. |
| `devices.sync.max_targets` | 50 | Devices a single fan-out or propagation run may write to (`DEVICE_USER_SYNC_MAX_TARGETS`). |
| `DeviceUserSyncProgress` TTL | 3600 s | The progress card disappears an hour after the last write instead of lingering forever. |

`hikvision:prune` expires `pending`/`sent` rows past the TTL and deletes failed rows past retention, so the
outbox shrinks on its own. A roster that stays unenrolled after a bulk sync is a TTL/poll-limit symptom, not a
lost command — re-running the sync only queues users the device has not acknowledged.

### ZKTeco outbox: user-write bounds and the operator escape hatch

| Knob | Default | Effect |
|---|---|---|
| `zkteco.dashboard.user_sync_expire_minutes` | 60 | A `DATA UPDATE user` the terminal never collected expires instead of staying pending (`ZKTECO_USER_SYNC_EXPIRE_MINUTES`). Swept on every poll. |
| `zkteco.rename_requeue_max_attempts` | 3 | Stop re-queueing a rename that the terminal accepts but does not apply (`ZKTECO_RENAME_REQUEUE_MAX_ATTEMPTS`). Counts attempts **at one specific name**, not writes per employee — see §6a. |
| `zkteco.device_name_max_bytes` | 24 | Firmware byte budget for `Name=`; see §6a. |

A still-pending write for the same `(device, pin)` is superseded before the newest one is queued, so a rename sweep
leaves **one** pending row per delivery channel rather than one per run.

When a terminal is stuck behind a large backlog, retire it by hand — nothing else can:

```bash
# See what is stuck, change nothing
php artisan zkteco:device-commands:purge --device=<serial> --dry-run

# Retire the pending rows so the terminal can poll for new work
php artisan zkteco:device-commands:purge --device=<serial>
```

Options: `--channel=getrequest|service_control`, `--status=pending,sent`, `--reason=<tag>`. Retired rows become
`failed` with `[purged-by-operator]` in `ack_payload`, so they stay visible as history and are not re-delivered.

## What can and cannot be copied

Biometric transfer between terminals is limited by the encoding, not by the code.

| Credential | Copies between terminals? | Notes |
| --- | --- | --- |
| Face photo, Hikvision → Hikvision | **Yes**, same model | An ordinary JPEG, re-uploaded with `FaceDataRecord` / `FDModify`. Requires the harvest to actually read the image (see below). |
| Fingerprint, Hikvision → Hikvision | **Unproven** | `fingerData` blobs are not documented as portable across units; behaviour varies by firmware. Not promised. |
| Fingerprint, ZKTeco → ZKTeco | Same-format firmware only | `biodata` is a ZKTeco template. |
| Card / PIN / password | **Yes** | Plain values, already portable across vendors. |
| Anything ZKTeco ↔ Hikvision | **No** | The encodings differ fundamentally. |

### Face harvest needs the image, and a URL is not an image

`FDSearch` returns `MatchList[]` whose entries carry `FPID` and **`faceURL`** — a link to the picture on the device.
Some firmware inlines `faceData` instead, and some wraps the list in an `FDSearchResult`.

`HikvisionPersonIngestionService::ingestFaceSearchWithReasons()` accepts all three shapes. A URL-only reply cannot be
stored: fetching it needs an outbound call, and this app is push-only and does not hold a reachable device address.
That case is recorded as `face-url-only` rather than dropped in silence, which is what used to happen — a length
check treated every URL as junk, so harvest captured nothing and reported success.

If the diagnostics inspector shows `face-url-only` for your terminals, inline images are unavailable on that firmware
and copying faces needs the outbound-fetch work, not another re-run of the harvest.

## 4.5 Incremental and forced runs

`DeviceUserSyncService::employeesToQueueForDevice()` decides per terminal what a bulk run may queue:

| Run | Queues | "Already there" check |
|---|---|---|
| **Sync selected** (`startSync()`) | Only users the terminal does not hold (`force = false`) | Hikvision `hikvision_device_users.status = active`; ZKTeco `zkteco_device_users` row whose `status` is not `deleted` — **plus credential checks** (below) |
| **Sync ALL employees → ALL devices** (`startSyncAll()`) | Everyone, `force = true` | none — the force path returns `null` and skips the filter |
| **Sync all devices** (`syncAllDevices()`) | Every **active** employee onto every approved device, incremental | same as Sync selected |
| **Sync selected devices** (`syncSelectedDevices()`) | Every **active** employee onto the ticked devices, incremental | same as Sync selected |
| **Retry failed** (`retryFailed()`) | Only the failed pairs, one job per device, `force = true` | none |

The filter is per vendor and per terminal, so a selected sync never re-pushes a roster a terminal already
holds. The ALL button is the opposite on purpose: without `force = true` it would be a silent no-op on a
terminal that already holds everyone, which is exactly the production regression the force path fixes.

**Credential-aware increment.** Roster presence alone is not "in sync": a user pushed PIN-only before their
face was enrolled stays present forever, and the old filter skipped them on every incremental run — the face
never reached the sibling terminal. `employeesToQueueForDevice()` now also re-queues a held user when we hold
a vendor face template for them (`device_user_templates`, the exact row the adapters send) and the terminal
has no acked delivery of the *current* template:

- **Hikvision:** latest `face_setup`/`face_modify` command is `acked` with `acked_at` not before the
  template's `captured_at`. No per-command template hash exists, so timestamps are the proof; an ack older
  than the current template delivered an older photo.
- **ZKTeco:** either the mirrored `face_template` hashes to the current `template_hash` (after the same
  tab/newline sanitization the wire command applies), **or** the latest `DATA UPDATE biophoto` command is
  acked with `acknowledged_at` not before `captured_at`.
- A failed/expired latest face command (both vendors settle expiry as `failed`) counts as not delivered and
  is re-queued — this is also what heals bulk runs whose face commands expired before the terminal polled.
- A template with a null `captured_at` (legacy rows only; `store()` always stamps it) accepts any existing
  ack as covering it, so it cannot be requeued forever.
- Employees with no vendor face template are unaffected. The rename path and its attempt cap are unchanged,
  except a renamed employee who is *also* face-owed stays queued past the cap: the cap stops futile rename
  loops, not missing credentials.

Note the limit of this rule honestly: an ack proves the terminal *accepted* the write, not that the face
matches — the same caveat as everywhere else in this document. And `device_user_sync_states.face_synced_at`
is still stamped at queue time; it is bookkeeping, not delivery proof.

Every run — employee-first or device-first — only ever pushes employees whose `erp_employees.employment_status`
is `approved` (see §12).

## 5. Fan-out rules

1. `DEVICE_USER_SYNC_ENABLED` gates all sync.
2. `DEVICE_USER_SYNC_FANOUT` gates automatic fan-out from inbound device data.
3. Targets must be **approved** and in the **same sector** as the source. Portable credentials (PIN, card, password) fan out to **both vendors**; each adapter drops biometric fields that do not belong to its vendor.
4. The source device is always excluded.
5. Biometrics are same-vendor only: ZKTeco face/fingerprint templates never reach a Hikvision adapter, and vice versa.
6. Fan-out is best effort: failures are logged and recorded in `device_user_sync_states`, never thrown into device ingestion.
7. `DEVICE_USER_SYNC_MAX_TARGETS` (default 50) bounds a single fan-out.

Loop prevention:

- ZKTeco import stores only changed templates and fan-out is cached per employee/vendor/source within the request.
- With `hikvision.sync.query_after_push` enabled (off by default), a Hikvision push queues a user query; the returned template has the same hash and does not trigger another fan-out.

## 6. UI

- **Attendance Devices** shows the vendor badge and, for Hikvision, the PushSDK profile: device ID, protocol, firmware, last heartbeat, pending commands, encryption state. Approval is unchanged and still requires a sector.
- **Register Users** lists approved ZKTeco and Hikvision terminals in one table with a Vendor column. The ZKTeco path is untouched; the Hikvision path queues an ISAPI person command and records the device-user row immediately (status `pending`, promoted to `active` on ack). The stat cards and the per-PIN command queue follow the selected device's own vendor, so a Hikvision selection shows real counts instead of zeros. Hikvision rows show 'Managed on device' rather than Edit/Delete, because those actions operate on `zkteco_device_users`.
- **Device User Sync** (`/machines-attendance/device-user-sync`) — rebuilt around the real question: which ERP
  employees are registered on which terminals.

  1. **Top section, side by side.** Left: the ERP employee list (search, sector filter, multi-select,
     pagination); each row shows the employee's **id-concatenated display name** (`Abdul Karim (233)`).
     Right: every approved terminal with its serial, the **sector it is posted to**, vendor, model, the
     **in-app** count and the **highest seen** count (§4.1a); expanding one shows the roster it actually holds,
     flagging any user that has no ERP match and offering a one-click removal. When nothing has been observed yet
     the row says `roster not observed yet` — never `0`, which would read as an empty device.
  2. **Dynamic comparison.** As soon as employees are selected, a card per employee renders a
     device × credential matrix (PIN / Card / Password / Face / Fingerprint) with the derived status and the last
     error, plus that employee's biometric inventory (face stored? which fingers? captured when?).
  3. **Actions.** **Sync selected → N device(s) / all devices** is incremental for **both** vendors — a user the
     terminal already holds is counted as already in sync instead of being queued again (§4.5).
     The armed **Sync ALL employees → ALL devices** is the opposite: `startSyncAll()` dispatches with
     `force = true`, and the confirm says it re-pushes users the terminals already hold. **Retry failed** re-pushes
     only the pairs marked `failed`, one job per device. **Harvest biometrics** asks devices for their templates;
     **Verify roster** asks them to re-report their users; **Export CSV** dumps the matrix. **Diagnose & fix
     selected** runs the `hikvision:doctor` checks for the chosen terminals — registry link (`ok`, `healed`,
     `missing`, `no_hikvision_row`), approval gate, roster, command outbox, last events, verdict and next action —
     rendered as a table. Resolving a terminal also repairs a stale `hikvision_devices.attendance_device_id`, so a
     terminal stuck at 0 registered because its link drifted is fixed by the same click. A ZKTeco terminal in the
     selection is listed as `not_hikvision`: the panel covers Hikvision links, rosters and commands. Console
     equivalent: `php artisan hikvision:doctor --device=<serial>`, which additionally prints the attendance day
     rows the mapped events produced. The page's checks live in
     `App\Services\Hikvision\HikvisionDeviceDiagnosis`; it deliberately mirrors the command's questions, so keep
     the two in step when a new gate is added.
  4. **Progress.** One bar over the whole run, driven by `wire:poll.2s` while the job is active, reporting queued /
     failed / already-in-sync pairs and the number of unreachable devices. A Hikvision terminal that cannot be
     resolved is resolved once, reported once and its pairs skipped (`unreachable_devices`) — it never fails one
     row per employee.
     The snapshot is written **at dispatch**, so a run reads `Queued — waiting for a worker` until the queue
     consumes it; if it stays there, the worker is not consuming the connection the app uses (`queue.default`),
     and no job is running — not even the mirror or fan-out ones. See
     [`PLESK_RUNTIME_RUNBOOK.md`](PLESK_RUNTIME_RUNBOOK.md) for the check and the fix.
  5. **Capability table**, restating §2 so an operator can see that cross-vendor biometrics are impossible.

  The page deep-links: `?employee=<erp_employee_id>` preselects an employee, `?device=<id>` preselects and expands
  a device. Both are used from the Attendance Devices row menu / drawer and the ERP Employees master page.

## 6a. Device user names carry the employee id

`ErpEmployee::deviceDisplayName()` builds the name written to a terminal and shown in the sync UI:

```
Abdul Karim (233)
└ name      └ emp code, digits only
```

- The number in parentheses is the HRM emp code with any `emp-` prefix stripped (`emp-233` → `233`), leading zeros
  dropped. An employee whose emp code carries no digits falls back to the internal `erp_employee_id`, so a name
  always ends in a number.
- The ERP id is the device PIN (ZKTeco) / `employeeNo` (Hikvision). The number shown in the name is the **emp code**,
  which is not necessarily the same value as the PIN — the PIN stays authoritative for matching a roster row.
- It is used by `DeviceUserSyncService::nameFor()` and `DeviceUserChangeService::nameFor()`, which feed both
  adapters: ZKTeco `DATA UPDATE user … Name=` and Hikvision `UserInfo.name`. Both the per-device internal
  control panels (ZKTeco ADMS dashboard, Register Users, the roster drawer) and the terminals themselves show it.
- **Existing device users keep their old name until re-synced.** Run **Sync all devices** (or per-device sync)
  after the change to propagate it; the roster is not rewritten by a read.
- An incremental run re-queues a user whose stored device name no longer matches the normalised display name, so a
  rename self-heals without a forced full re-push. Users already carrying the correct name are still counted as
  skipped.

### Firmware-safe names

ZKTeco firmware keeps `Name=` in a fixed byte buffer and expects ASCII, so `DeviceSafeName` normalises every name
before it is stored or sent:

| Vendor | Budget | Notes |
| --- | --- | --- |
| ZKTeco | `ZKTECO_DEVICE_NAME_MAX_BYTES` (40) | ASCII only; `·`/accents transliterated (`José` → `Jose`) |
| Hikvision | `ZKTECO_HIKVISION_NAME_MAX_BYTES` (32) | UTF-8 kept (the ISAPI name field accepts it) |

The ZKTeco budget is **40, not 24**. A production terminal was holding a 37-byte legacy name
(`Md Nazrul Islam Liton (#1 · emp-100)`), which proves its buffer is at least that large — 24 was cutting names that
fit. A firmware with a smaller real limit fails *silently*, so do not raise it further without checking one PIN with
`php artisan zkteco:name-probe`.

- ` (233)` is preserved and only the human name gives up bytes, so the employee number always reaches the terminal.
- The **stored** roster name is the same string that was sent. That is what stops the rename loop: the terminal
  reports back exactly what it stored, so it matches and is not re-queued.

### Roster pane: directory-name fallback (display only)

The right-hand device roster shows two different truths, and conflating them caused the production
"— · PIN …" rows (attendance.ciphercall.dev, Hikvision GR9698577): the employees *were* on the terminal, but the
local mirror's device-reported `name` was null, so every row rendered as an em-dash while still badging
**Matched** (matched = PIN is an active ERP id, not "name confirmed").

Why Hikvision rows are nameless: pushes record only `sent_name` at queue time
(`HikvisionUserSyncAdapter::recordQueuedUser()`), deliberately — writing the request into `name` too (as
ZKTeco does) made the pane claim "Name applied" before the terminal echoed anything. `name` fills only from
a processed `user_setup` ack or a `user_search` read-back; a bulk push whose acks were dropped (a known
failure mode, see `hikvision:reconcile-users`) leaves ~all rows pending with a null name, and
card/fingerprint/face ingestion creates nameless skeleton rows too.

`DeviceUserSyncStatusService::deviceRoster()` therefore resolves the ERP directory display name
(`ErpEmployee::deviceDisplayName()`, via `displayNames()`) keyed by `employee_id ?: pin/employee_no` and
returns, per row:

- `name` — what the pane prints: device-reported name when present, else the directory name, else `—`.
- `directory_name` — the resolved directory name (or null).
- `name_source` — `device` | `directory` | `none`: where the printed name came from.
- `name_state` — unchanged tri-state from `nameApplied()` (`applied`/`not_applied`/`unknown`); a directory
  fallback **never** renders "Name applied".

The Blade badges the fallback rows **Directory name** (neutral) so the operator can see at a glance which
names the terminal itself has confirmed. Orphan rows (no ERP match) keep `—` with the existing Remove
affordance.

### Hikvision roster read-back now completes a sweep

Verify read only the first page (position 0, `user_query_limit` rows), so on a 617-user terminal names could
never backfill beyond row 30 — and Rebuild was identical to Verify for Hikvision. Now:

- `ingestUserSearch()` **chains pages**: "more remains" is decided by `totalMatches` first, then
  `responseStatusStrg = MORE`, then the short-page rule; the next page is queued at
  `position += returned`, bounded by `hikvision.sync.user_search_max_pages` rows walked. Targeted
  single-employee searches never chain. `hikvision:reconcile-users` gets the whole roster through the same
  chaining (its single 100-row request is now just page 1).
- **Rebuild is distinct for Hikvision**: `HikvisionUserSyncAdapter::queryForced()` supersedes open
  `pending`/`sent` `user_search` rows for that device (marked `failed` with a superseded reason — the
  queue's convention) and queues a fresh position-0 search, mirroring ZKTeco `forceQueueUsersQuery()`.
  `DeviceUserSyncService::rebuildRoster()` uses it for Hikvision; Verify keeps the non-force `query()`.
- **High-water**: a sweep that provably completes (`totalMatches` known and reached) records
  `observed_user_high_water` on the attendance device, so Hikvision no longer reads "roster not observed
  yet" forever. Partial/short pages without a known total record nothing — a truncated reply must not
  understate the roster. No destructive reconcile runs on partial data.

Known residual: `enqueue()` drops other pending roster-wide `user_search` rows for the same device when a
new one is queued, so a slow terminal's in-progress sweep can restart from position 0 when the ten-minute
reconcile fires. That delays completion; it cannot loop or delete anything.
- Rows written before this change (`Abu Hanif (#94 · emp-193)`, `Abu Hanif (#94)`) are migrated to the simple form on
  the next push.
- Searching the ERP panel accepts the bare number (`233`) and matches both `emp-233` and a plain `233` emp code.

### Rename loop protection is scoped to the name, not the history

`zkteco.rename_requeue_max_attempts` (default 3) stops a rename that the terminal accepts but never applies.
`DeviceUserSyncService::renameAttemptsForName()` counts only commands whose template carries **the exact name being
pushed** (`Name=Abu Hanif (193)`), matched literally rather than with a `LIKE` on the name so a `%` or `_` in a name
cannot over-match.

> **Rule for future changes:** a retry guard must be scoped to the thing being retried, never to the aggregate
> history of the row. Counting every `DATA UPDATE user` write for a pin (the first implementation) meant a terminal
> with a long command history could never be renamed again: months of earlier writes already exceeded the cap, so
> every rename was skipped. The symptom was new names reaching all Hikvision terminals but **none** of the ZKTeco
> ones, while the log blamed the device.

When the guard does skip, it logs `expected_name`, `terminal_reports`, `attempts` and `max_attempts`, so it is clear
the run chose not to push rather than that the terminal failed.

### Diagnostic: did the rename get queued, and did the device take it?

> **Correction:** an earlier version of this section said the local roster row proved what had been *sent*. That is
> **wrong**. Both importers overwrite `name` with whatever the device reports
> (`ZktecoDeviceUserImportService::applyRowToUser()`, `HikvisionPersonIngestionService`), so `name` is the terminal's
> truth, not our intent. A failed push used to leave no trace at all.

The two are now recorded separately on both device-user tables:

| Column | Meaning |
| --- | --- |
| `sent_name` | The last name we queued for this employee |
| `name` | What the terminal reports back (overwritten by the import) |
| `name_confirmed_at` | Stamped only when the reported name equals `sent_name` |

The roster drawer shows a badge per row: **Name applied** (`name === sent_name`), **Not applied** (`sent_name` set,
names differ — with a `sent: …` line), or no badge (never pushed since this landed).

| Observed | Meaning |
| --- | --- |
| `sent_name` null | Never pushed since this feature landed |
| `Not applied` | Queued but the terminal kept an older name — look at the device, the command form, or the budget |
| `Name applied` | The terminal echoes what we sent |

### Verifying one employee before a full re-push

```bash
php artisan zkteco:name-probe 100 --device=VGU6251500098 --syntax=both
```

Pushes that one name, asks the terminal to report the user back, and prints PASS/FAIL **for each command form**:
`user` (what this codebase has always sent) and `userinfo` (what ZKTeco documents for person records). Both forms are
acknowledged by the terminal, so an ack proves nothing — only the reported name does. Use it before changing
`ZKTECO_USER_WRITE_SYNTAX`, and before raising the byte budget. It touches one PIN.

- `user` applied → the form is fine; the byte budget was the problem.
- only `userinfo` applied → set `ZKTECO_USER_WRITE_SYNTAX=userinfo`.
- neither applied → do not re-sync the roster; something else is refusing the write.

### Operator escape hatches

| Tool | Use when |
| --- | --- |
| **Sync ALL employees → ALL devices** | One terminal holds an outdated name. `force = true` bypasses the rename guard entirely. |
| `zkteco:device-commands:purge --device=<sn> --dry-run` | The outbox itself is jammed and the terminal is behind a backlog. |
| `php artisan devices:sync-users …` | Scripted re-push for a specific employee/device. |

## 7. Commands

```bash
# Queue one employee to every approved device
php artisan devices:sync-users --employee=1042 --all-approved

# Queue one employee to specific devices
php artisan devices:sync-users --employee=1042 --device=3,4

# Every ERP employee to every approved device, and harvest biometrics too
php artisan devices:sync-users --all --all-approved --biometrics

# Preview targets
php artisan devices:sync-users --employee=1042 --all-approved --dry-run
```

The command is incremental like **Sync selected** — it calls `syncEmployees()` without `force` and has no force
switch, so it queues only users the terminals do not already hold. A full re-push exists only as the page's
**Sync ALL employees → ALL devices** button.

### Rebuilding a roster mirror

```bash
# Show every approved device: in-app count vs the count it reported, then queue a full user query
php artisan zkteco:roster-rebuild VGU6251500098

# Preview only
php artisan zkteco:roster-rebuild --dry-run
```

The same operation is the page's **Rebuild roster** button. It forces the user query (superseding one already active,
which a plain **Verify roster** would let suppress) and queues **nothing destructive**. Users that appear afterwards
and have no ERP match show up as orphans for review — rebuilding a mirror is never permission to delete from a
terminal.

### Re-pushing names still stored in the legacy format

```bash
# Queue a rename for every roster row still named "Abu Hanif (#94 · emp-193)"
php artisan zkteco:re-push-legacy-names

# One device, preview only
php artisan zkteco:re-push-legacy-names VGU6251500098 --dry-run
```

The same operation is the page's **Re-push legacy names** button (confirm-armed). A row written before the
`Name (233)` format never converges on its own: the incremental sync reaches the rename attempt cap and stops. This
path deliberately **bypasses that cap**, because the cap exists to stop an automatic loop, not to refuse a human.
Rows with no ERP employee are skipped — there is no name to converge to, and they belong in orphan review instead.

## 8. Adding a third vendor

Implement `Adapters\DeviceUserSyncAdapter` (`push`, `delete`, `query`, `requestBiometrics`), register it in
`DeviceUserSyncService`, and add the vendor case to `syncEmployeeToDevice()`. The canonical store, fan-out rules,
status matrix, propagation service, and UI do not change. Only add a vendor-specific command builder if the device
protocol differs.

## 9. Known limitations

- Cross-vendor face and fingerprint conversion is not implemented and is not possible with vendor-provided data.
- Hikvision face sync requires a JPEG; the application does not have an employee photo library, so face data must
  originate from a Hikvision terminal or the face search command.
- ZKTeco biometric read-back depends on the terminal answering `DATA QUERY tablename=biodata|biophoto`. Firmware
  that does not serve those tables simply returns nothing; the harvest reports zero and the page keeps showing the
  previous state.
- Same-model propagation cannot help a device whose `model` is blank — it is skipped by design rather than
  attempted blind.
- The roster counts are two separate facts (§4.1a): what we mirror, and the highest number of users ever observed
  in one reply. Neither is the terminal's roster size — the protocol cannot report that. A terminal shows
  `roster not observed yet` until something is observed, and the mirror can lag users that exist only on the device
  until **Rebuild roster** runs. A reply that would clear more than 20% of the mirror does not prune automatically
  (§4.1b); it needs an operator.
- The Biometric condition panel's roster-presence column reads the same mirror, so it inherits that limitation: a
  peer showing `no user` may simply mean the mirror has not imported that user yet.
- ZKTeco stores a single `fingerprint_template` string per device user; the canonical store keeps it as `finger_id=0`. Hikvision stores per-finger templates.
- The ZKTeco repair command (`zkteco:repair-attendance-requests`) intentionally ignores Hikvision rows. Hikvision has its own repair, `hikvision:repair-attendance-requests`, which rebuilds in/out from `hikvision_access_events` and is scheduled every 15 minutes. It is merge-only: it never deletes a row and never clears a value ZKTeco owns on a `mixed` row.

## 10. Attendance ingestion and repair

- A Hikvision punch updates `new_attendance_requests` exactly like a ZKTeco punch: earliest usable punch is **in**, every later punch moves **out**, one `(employee_id, request_date)` row, `device_type = hikvision` (or `mixed` when ZKTeco also punched that day).
- Attendance is written only when the event is classified `access`, carries a numeric employee number, and the device is approved with a sector. Every rejection is logged as `hikvision.event_skipped` with a `reason` (`no_event_time`, `no_employee`, `not_access`, `device_not_approved`), so a dropped punch is never silent.
- A terminal clock ahead of the receive day is shifted back by the delta days, keeping the device HH:MM (config `hikvision.attendance_repair.clamp_receive_time`, default on). The original stamp is kept in `hikvision_access_events.payload.device_time_raw`.
- `hikvision:repair-attendance-requests` (`--days`, `--from`, `--to`, `--employee-id`, `--pretend`, `--force`) recomputes in/out for `hikvision` and `mixed` rows from surviving access events. Access events are never pruned (`hikvision:prune` deletes raw logs only), so repair remains possible after raw-log retention has expired.
- Repair is safe to run alongside the ZKTeco repair: the ZKTeco command selects `device_type = 'zkteco'` only and the Hikvision command never deletes.

## 11. Event pull (works when push is broken)

The terminal stores its own access-event log. `hikvision:pull-events` reads it over the command
channel (`POST /ISAPI/AccessControl/AcsEvent`), which is the same channel `CommandRequest` already
uses — so attendance works even if `POST /Event` never arrives, and punches already on the device
are recoverable.

- Scheduled every 5 minutes (`hikvision.events.pull_interval_minutes`), gated on
  `hikvision.events.pull_enabled` (config default, no `.env` needed).
- Cursor-based: each pull starts at `hikvision_devices.settings.last_event_pull_at` minus a
  5-minute overlap that absorbs clock skew. The overlap is harmless because `event_hash` is unique.
- The device pages with `responseStatusStrg = MORE`; the next page is queued at
  `searchResultPosition + numOfMatches`, capped by `hikvision.events.pull_max_pages`.
- Pulled items are mapped onto the **same** payload shape the push path produces, so one
  normaliser and one attendance gate serve both transports. A punch seen by both collapses to one
  row.
- Manual: `php artisan hikvision:pull-events --device=<id> --days=1`, or the **Pull events** button
  on the diagnostics panel. `--pretend` prints the window without queueing.

`UpgradeData` and `UpgradeStatus` are answered with the spec's success envelope so the terminal
does not retry-loop on a 404. A device request rejected by `EnsureHikvisionAuthenticated` is now
recorded in `hikvision_raw_logs` with status 401 and logged as `hikvision.request_rejected`, so a
rejected `Event` is visible instead of invisible.

## 12. Active-only scope

Terminals must hold **active** employees only. The ERP directory feed (`GET /api/v1/getemployeelisturl`) is
already approved-only, but the local mirror never pruned, so terminated staff lingered on every device.

- `erp_employees.employment_status` (`approved|terminated`, default `approved`) and `status_changed_at` are
  the local truth. `ErpEmployee::scopeActive()` filters on it.
- The employee list on this page, `DeviceUserSyncService::syncEmployees()`, `syncAll()` and
  `syncEmployeeToDevice()` all enforce it — a queued job that captured an id before the termination can never
  push that employee back onto a terminal (`device_sync.skip_inactive_employee` in the log).
- `ErpMasterDataSyncService::sync()` writes `approved` on every row it receives and then sweeps the rows it did
  not see: they become `terminated`. The sweep is guarded against a truncated ERP response by comparing the
  fetched directory with the **previous directory size** (`erp.directory.last_count`, 90-day cache), not with the
  local row count — the local mirror is normally *larger* than the directory, and that backlog is exactly what
  the first sweep has to clear (a 956-row mirror against a 738-employee directory is a 77 % ratio and a local
  baseline would block it forever). Refuse the sweep only when the directory drops below
  `ERP_PRUNE_MISSING_MIN_RATIO` (default `0.8`) of the previous read; disable entirely with
  `ERP_PRUNE_MISSING_DIRECTORY=false`. A genuine mass layoff is expected to arrive through the HRM lifecycle
  events; if it must come from the directory, lower the ratio for that one run.
- `php artisan zkteco:sync-erp-master-data --pretend` previews the sweep (same guard, no writes); `--force`
  applies it. The summary prints `directory=` (feed size, the truth), `employees=` (local rows) and
  `terminated=` (rows marked terminated this run) — see the reconciliation table in
  [`PLESK_RUNTIME_RUNBOOK.md`](./PLESK_RUNTIME_RUNBOOK.md).
- The devices still hold the terminated employees until the delete runs. After the first sweep, use
  **Purge inactive** on this page (or let the next lifecycle event delete the individual employee), then
  **Verify roster** once the terminals poll — the per-device "registered" badge only drops when the command has
  been applied.
- The HRM lifecycle event (§14) marks the employee `terminated` immediately, without waiting for the 02:30 sweep.

## 13. Device-first sync and purge inactive

The **Registered on devices** card has the device-first controls next to the device list:

| Control | Effect |
|---|---|
| **Sync all devices** | Every active employee in scope → every approved ZKTeco/Hikvision device, one click, incremental |
| **Sync selected devices** | Same, limited to the ticked devices (`$selectedDevices`) |
| **Purge inactive** | Confirm-armed. For each device in scope, deletes roster users whose employee is not active (or was never matched to an `erp_employees` row) |
| **Sync ERP employees** | Confirm-armed. Queues `SyncErpMasterDataJob` — the same reconciliation the daily 02:30 command runs — and reports the counts on the next poll (`ERP directory: 738 · local: 956 · terminated: 218`) |

The ERP sync runs on the queue, not inline: it walks every ERP sector over HTTP and would outlive a web request
on the Plesk host. The line under the buttons is the last outcome (written by either the button or the cron), so
`directory=0 — ERP API disabled or unreachable` is visible without a shell.

Order matters: **Sync ERP employees** → then **Purge inactive**. Purging first computes "inactive" against the
old status set and deletes nothing.

Purge runs through `DeviceUserChangeService::apply($ids, 'delete', 'manual_purge', [$deviceId])`, so each
device's outcome is reported individually and an offline device keeps a pending task for the retry cron.
"Select page", "Clear" and the employee-first action bar are unchanged.

**Nightly safety net.** The scheduler runs `devices:nightly-sync` every day at 00:00 local
(`APP_TIMEZONE`, default `Asia/Dhaka`): it first refreshes the approved ERP directory through the same
`ErpMasterDataSyncService::sync()` as `zkteco:sync-erp-master-data --force`, then runs the incremental
device-first sync described here (`DeviceUserSyncService::syncAll()` — every active employee × every
approved device, queuing only missing, renamed, or face-owing users). If the directory refresh fails, the
device push still runs from the existing mirror. Gates: `DEVICE_NIGHTLY_SYNC_ENABLED` (default `true`) and
`DEVICE_NIGHTLY_SYNC_SCHEDULE` (default `00:00`); manual run `php artisan devices:nightly-sync`.

## 14. Employee lifecycle sync from HRM

`POST /api/v1/integration/employee-device-sync` (outside the auth guards, bearer-checked against
`INTEGRATION_SERVICE_TOKEN`) accepts one lifecycle event from `hrm`:

```json
{
  "event": "approved|terminated",
  "request_id": "uuid",
  "occurred_at": "2026-11-29 10:00:00",
  "employee": { "id": 101, "emp_id": "emp-101", "pin": 101, "name": "Rahim Uddin" },
  "sector_id": 1
}
```

- `approved` upserts the employee locally (`employment_status = approved`) and queues a user registration on
  every approved device; `terminated` flips the employee to `terminated`, deletes them from every device and
  marks the local roster row deleted (ZKTeco `status = deleted` + soft delete; Hikvision `status = deleted`) so
  the ADMS snapshot reconcile cannot resurrect them.
- `request_id` is the idempotency key (`device_user_change_batches.request_id` unique): a redelivered event
  returns the original per-device report and queues nothing.
- The response is the report the HRM toast shows:

```json
{
  "success": true,
  "devices": [
    { "device_id": 3, "device_name": "Hikvision GR9698632", "device_type": "hikvision", "status": "updated", "reason": null },
    { "device_id": 1, "device_name": "VGU6251500098", "device_type": "zkteco", "status": "pending", "reason": "offline" }
  ],
  "summary": { "updated": 1, "pending": 1, "employees": 1, "tasks": 2 }
}
```

Reason codes: `offline` (no contact inside the presence window), `not_linked` (Hikvision profile not resolved),
`missing_profile` (no serial), `unsupported`, `queue_error`. Status is `updated` when the command was queued,
`pending` when the device was unreachable, `partial` when a bulk run mixed both.

Full contract, both directions: [`EMPLOYEE_DEVICE_LIFECYCLE.md`](./EMPLOYEE_DEVICE_LIFECYCLE.md).

## 15. Pending devices and the retry cron

- `device_user_change_tasks` holds one row per employee×device×action: `pending|queued|expired`, `attempts`,
  `last_error` (the reason code), `available_at`, `processed_at`. `device_user_change_batches` holds the
  per-request header and the stored report.
- `php artisan devices:retry-user-changes` runs every `DEVICE_CHANGE_RETRY_INTERVAL_MINUTES` (default 5,
  `withoutOverlapping`), re-checks reachability and queues only the tasks whose backoff has elapsed
  (`5, 15, 30, 60, 120, 240` minutes, `DEVICE_CHANGE_RETRY_MAX_ATTEMPTS` 6, `DEVICE_CHANGE_RETRY_EXPIRE_HOURS`
  24). Disable with `DEVICE_CHANGE_RETRY_ENABLED=false`.
- A retry replays **only** the stored employee×device pair. It never re-reads the ERP directory or a device
  roster, so a terminal that comes back online receives exactly the change it missed — nothing else.
- Presence windows: ZKTeco `ZKTECO_ONLINE_MINUTES` (2, from `/iclock` raw logs), Hikvision
  `HIKVISION_ONLINE_MINUTES` (10, from `hikvision_devices.last_seen_at`).
