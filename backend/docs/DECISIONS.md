# Decisions

Append-only log of technical decisions that are not obvious from the code. One short entry per decision:
**what** was chosen, **why**, and **what was rejected**. Newest at the bottom. Keep it terse — this is a memory
aid for future work, not prose documentation. Behaviour details live in the linked docs.

---

## 2026-12-08 — ZKTeco terminal stopped uploading after one check-in

**Decision:** every table-upload ack must echo the device's session token.
`AdmsController` now returns `sessionCookieHeaders()` on the `rtlog`/`rtstate`/`options` fallthrough as well.

**Why:** that branch was the only upload ack returning `plain('OK', [], $request)` with no headers. SenseFace
rejects an ack without its token cookie, re-uploads the same rows forever, and stops polling `getrequest`.

**Rejected:** treating it as a device fault — the server was verified healthy (ping, init handshake, token) for the
real serial while the terminal stayed silent.

See [`ZKTECO_ACCESS_CONTROL.md`](ZKTECO_ACCESS_CONTROL.md).

---

## 2026-12-08 — Bound the ZKTeco user-sync outbox

**Decision:** expire `DATA UPDATE user` rows the terminal never collected
(`ZKTECO_USER_SYNC_EXPIRE_MINUTES`, default 60), and supersede a still-pending write for the same
`(device, pin)` before queueing the newest one. Add `zkteco:device-commands:purge` as the operator escape hatch.

**Why:** query commands already expired and deduped; user writes did neither, so a rename sweep could leave
thousands of undeliverable rows pending forever with no way to clear them.

**Rejected:** an unbounded queue relying on the device eventually catching up — it never does behind a backlog.

See [`DEVICE_USER_SYNC.md`](DEVICE_USER_SYNC.md) §4.4.

---

## 2026-12-08 — Device names are `Name (empNumber)`

**Decision:** `ErpEmployee::deviceDisplayName()` produces `Abdul Karim (233)`. The number is the HRM emp code with
`emp-` stripped and leading zeros dropped, falling back to the internal `erp_employee_id` when the code has no
digits. Applied identically to ZKTeco `Name=` and Hikvision `UserInfo.name`.

**Why:** operators need to identify the ERP employee on the terminal itself, and one readable number is enough.

**Rejected:** appending both ids with a middle dot (`Abu Hanif (#94 · emp-193)`) — unreadable on a small screen,
32 bytes, and non-ASCII, so outside what the firmware can store.

See [`DEVICE_USER_SYNC.md`](DEVICE_USER_SYNC.md) §6a.

---

## 2026-12-08 — Names are normalised for the firmware budget

**Decision:** `App\Support\Devices\DeviceSafeName` makes every device name ASCII and fits it to
`ZKTECO_DEVICE_NAME_MAX_BYTES` (24, ZKTeco) or `ZKTECO_HIKVISION_NAME_MAX_BYTES` (32, Hikvision). The `(233)` tail
is preserved; the human name gives up the bytes. The **stored** roster name is exactly the string that was sent.

**Why:** firmware truncates what it cannot store, and the roster import writes back the truncated value. Storing
what is sent makes the stored name and the terminal's report comparable, which is what lets a rename converge.

**Rejected:** normalising only at send time — the stored name would then never match the device's report and every
sync would re-queue the same rename.

See [`DEVICE_USER_SYNC.md`](DEVICE_USER_SYNC.md) §6a.

---

## 2026-12-08 — Rename retry guard is scoped to the name being pushed

**Decision:** `DeviceUserSyncService::renameAttemptsForName()` counts commands whose template carries **the exact
expected name**, matched literally (`str_contains` on `Name=<expected>\t`), not with a `LIKE` on the name.
`ZKTECO_RENAME_REQUEUE_MAX_ATTEMPTS` therefore means "attempts at one name".

**Why:** the first implementation counted every `DATA UPDATE user` row ever written for a pin. A terminal with a
long command history already exceeded the cap, so every rename was silently skipped — new names reached all
Hikvision terminals and none of the ZKTeco ones, while the log implied the device was at fault.

**Rejected:** counting all name writes per pin (caused the regression above); `LIKE '%Name='.$name.'%'` (a `%` or
`_` in a name would over-match).

> **Rule:** a retry guard must be scoped to the thing being retried, never to the aggregate history of the row.

See [`DEVICE_USER_SYNC.md`](DEVICE_USER_SYNC.md) §6a.

---

## 2026-12-08 — The local roster row is the diagnostic for "was it queued?"

**Status: superseded by the entry below.** The reasoning was wrong.

**Decision:** treat the local `zkteco_device_users` / `hikvision_device_users` row as proof of what was last *sent*,
not what the device confirmed, and document the split: a stale local row means the rename never queued
(server-side); a fresh local row with a stale terminal means it queued but was not applied (device-side).

**Why it was wrong:** `queueUserRegistration()` seeds the local row optimistically at queue time, but **both
importers later overwrite `name` with whatever the device reports**. So the row is the terminal's truth, not our
intent, and a failed push left no trace at all. Following this diagnostic sent two rounds of investigation after the
device when the real gap was that nothing recorded what had been asked for.

See [`EMPLOYEE_DEVICE_LIFECYCLE.md`](EMPLOYEE_DEVICE_LIFECYCLE.md).

---

## 2026-12-08 — Record what we sent separately from what the device reports

**Decision:** both device-user tables carry `sent_name` (the last name queued) alongside `name` (what the terminal
reports) and `name_confirmed_at` (stamped when they match). The roster panel shows **Name applied** / **Not applied**
per row, with the sent value on a mismatch.

**Why:** `name` alone cannot distinguish "we never pushed", "we pushed and the device ignored it", and "it worked".
That is exactly the ambiguity that made earlier fixes unverifiable. Two columns make it a one-glance answer.

**Rejected:** a computed-only comparison in the panel — it needs a stored `sent_name` to compare against, and the
import overwrites the row before anyone can look.

See [`DEVICE_USER_SYNC.md`](DEVICE_USER_SYNC.md) §6a.

---

## 2026-12-08 — Hikvision renames use Record, then Modify on "already exists"

**Decision:** `queueUserSync()` enqueues `POST UserInfo/Record`; `applyResults()` turns a `statusCode` 6 /
`…AlreadyExist` rejection into a one-off `PUT UserInfo/Modify`. `SetUp` is no longer used for renames.

**Why:** `SetUp` is documented as create-or-replace but "not every firmware has it". When a firmware does not honour
it as a replace, renaming an existing person silently does nothing while the command is acknowledged as successful.
Record-then-Modify is the portable upsert from Hikvision's integration guidance.

**Rejected:** `SetUp` for the rename path (silent no-op on some firmware); changing the HTTP method blindly (some
firmware wants POST where the guide says PUT and answers `methodNotAllowed`).

See [`HIKVISION_PUSH_SDK.md`](HIKVISION_PUSH_SDK.md) §5.

---

## 2026-12-08 — `command_data` must be base64-decoded before reading

**Decision:** always decode a stored Hikvision command before inspecting it:
`json_decode(base64_decode($command->command_data, true), true)`.

**Why:** `HikvisionCommandBuilder::jsonCommand()` stores base64. Both `recordAckedUserSetup()` and the new
Record→Modify fallback were reading it as raw JSON, which returns `null` silently — so an acked setup never recorded
the name that was sent, and the fallback never fired. A test caught the second one.

**Rejected:** relying on the model to decode — `command_data` holds base64 of either JSON or boundary data, so the
decode belongs at the read site.

See [`HIKVISION_PUSH_SDK.md`](HIKVISION_PUSH_SDK.md) §5.

---

## 2026-12-08 — The ZKTeco person-write command form is not settled

**Decision:** keep sending `DATA UPDATE user\tPin=…\tName=…` by default, and settle the question with
`php artisan zkteco:name-probe <pin> --device=<serial>` before changing anything.

**Why:** ZKTeco's command reference documents `DATA UPDATE USERINFO` for person records; the repo has no vendor
source for the `user` form, and the terminal acknowledges the command either way, so an ack proves nothing. Changing
the form for 617 users on a hunch is not acceptable; a one-PIN probe that queries the user back settles it with
evidence.

**Rejected:** switching to `USERINFO` blindly (no proof, risks a different silent failure on 617 users); assuming the
`user` form works because it is acknowledged.

**Update:** `ZKTECO_USER_WRITE_SYNTAX` now exists, and `zkteco:name-probe --syntax=both` runs both forms against one
PIN and reports which actually lands. The default stays `user` until that says otherwise.

See [`ZKTECO_ACCESS_CONTROL.md`](ZKTECO_ACCESS_CONTROL.md).

---

## 2026-12-08 — The ZKTeco name budget is 40 bytes, not 24

**Decision:** raise `ZKTECO_DEVICE_NAME_MAX_BYTES` from 24 to **40**.

**Why:** a production terminal was holding a 37-byte legacy name
(`Md Nazrul Islam Liton (#1 · emp-100)`), which proves its buffer is at least that large. 24 was truncating names
that fit — `Md Nazrul Islam Liton (100)` needs only 27 — and the truncation itself then looked like a failed rename.

**Rejected:** keeping 24 "to be safe" — the safety argument was an assumption, and the field evidence contradicts it.
A smaller real limit fails silently, so the value is verified per terminal with `zkteco:name-probe`, not guessed.

See [`DEVICE_USER_SYNC.md`](DEVICE_USER_SYNC.md) §6a.

---

## 2026-12-08 — Queue-time must never fill `name` (correcting my own badge bug)

**Correction.** For Hikvision, `recordQueuedUser()` wrote the requested name into **both** `name` and `sent_name`.
Since the "Name applied" badge compares those two columns, it was always true — it reported 617/617 applied while the
displayed names showed the old format. The badge was structurally incapable of reporting a failure.

**Decision:** `name` is written **only** from a device report. Queue-time writes `sent_name` alone, and `nameApplied()`
returns `null` (unknown) until the device has actually reported something. Applies to both vendors.

**Why:** an observability column that can only say "ok" is worse than none — it actively hides the failure it was
added to expose.

**Rejected:** keeping the optimistic mirror "so the list is populated before the device answers" — the row already
exists with a `pending` status, so nothing is gained by falsifying the name.

See [`DEVICE_USER_SYNC.md`](DEVICE_USER_SYNC.md) §6a.

---

## 2026-12-08 — A face is a photo, so it *is* portable (correcting an earlier conjecture)

**Correction.** Mid-investigation I suggested face templates might not be portable at all between Hikvision
terminals. That was wrong. A **face photo** is an ordinary JPEG and moves between units fine; what is not portable
is a *face feature template*. The harvest path was correctly designed around the photo — it simply never downloaded
it.

**Decision:** treat face copying between same-model Hikvision terminals as supported, fingerprint copying as
**unproven**, and any cross-vendor copying as **impossible**. The UI and docs state this rather than implying all
biometrics move.

See [`DEVICE_USER_SYNC.md`](DEVICE_USER_SYNC.md) → "What can and cannot be copied".

---

## 2026-12-08 — Face harvest must distinguish a URL from an image

**Decision:** `ingestFaceSearchWithReasons()` detects `faceURL` explicitly (`/…`, `http://`, `https://`) instead of
using a byte-length heuristic, accepts `faceData` inline, and reports a named reason when nothing was captured
(`face-url-only`, `no-face-data`, `face-too-small`, `no-match-list`). Accept it in all three field shapes:
`MatchList`, wrapped `FDSearchResult.MatchList`, and a single bare match.

**Why:** the previous guard was `strlen($face) < 200 → continue`. `FDSearch` returns a **URL**, which is far shorter
than 200 bytes, so every match was discarded and harvest captured nothing — while the page reported success because
it only counted commands queued. The failure was invisible for months.

**Rejected:** downloading the image in this change — the app is push-only, `hikvision_devices.ip` is never written,
and there is no port column, so there is no address to dial. That needs its own decision and a reachability check,
not a guess bundled into a bug fix.

---

## 2026-12-08 — Replacing a face uses FDModify, not a second FDSetUp

**Decision:** `faceSetUp()` (FaceDataRecord) creates the first face; `faceModify()` (FDModify) replaces one. A
rejected upload whose error reads "already exists" (`deviceUserAlreadyExistFace` / statusCode 6) is converted into
the modify form, reusing `isAlreadyExistsResult()` and carrying the original image across from the rejected command's
multipart body.

**Why:** uploading a second face for an `FPID` that already has one is rejected, so a re-harvest or a re-name would
silently fail every time.

**Rejected:** one form for both — the vendor distinguishes create from replace, and the create form fails once a face
exists.

See [`HIKVISION_PUSH_SDK.md`](HIKVISION_PUSH_SDK.md) §5.

---

## 2026-12-08 — The biometric panel reports delivery, never "template matched"

**Decision:** the new **Biometric condition** card shows captured templates (count, source device, time) and, per
same-model peer, only the delivery state and roster presence. It never claims a peer's stored template matches the
source.

**Why:** no table records a per-peer template confirmation. The data to say "peer X holds biometric Y" does not
exist, so rendering it would be invented. The panel therefore answers "was it captured" and "was it sent and held"
as separate facts — enough to tell a harvest failure from a delivery failure, which is the distinction that was
missing while this feature was silently dead.

**Rejected:** deriving "matched" from `device_user_sync_states` alone — a state row means we queued the user, not
that the template landed.

**Decision (same change):** the panel calls `BiometricTemplatePropagationService::peerTargetsFor()` rather than
re-testing vendor/model itself, and non-eligible devices are reported with their reason (`vendor-mismatch`,
`model-unknown`, `model-mismatch`) instead of being hidden.

**Why:** two copies of the "same model" rule drifting apart is precisely how Hikvision propagation stayed dead
while the UI looked healthy.

See [`DEVICE_USER_SYNC.md`](DEVICE_USER_SYNC.md) §4.3a.

---

## 2026-12-08 — Reconcile is gated on the device's own user count

**Decision:** `reconcileToPins()` only soft-deletes users absent from a reply when the parsed rows are consistent
with the `count` the device reported for itself. A missing count means **no reconcile** (`count-unavailable`), not
permission to reconcile.

**Why:** reconcile is destructive — it soft-deletes every local PIN the reply omits. A truncated reply and a terminal
that genuinely lost users are indistinguishable from the rows alone, so a short reply silently deleted live users
from the mirror. One terminal was found holding 1200+ users while the page reported 617. The count is the only
evidence that separates the two cases and it already arrives with the request, so no new plumbing was needed.

**Rejected:** treating a missing count as permission to reconcile. That keeps auto-cleanup working but preserves
exactly the failure being fixed. The trade runs the other way on purpose: a stale row is recoverable, whereas a
soft-deleted live user disappears from the sync page and from orphan review until the roster is re-imported. The
cost is that a firmware which omits `count` leaves the mirror append-only until an operator runs **Rebuild roster**;
`zkteco.roster_reconcile_skipped` reports which case is happening.

**Rejected:** reusing `registered_users_count` for the device's own figure. It means "rows in our mirror", so
overloading it would have re-created the conflation that hid the gap.

**Decision (same change):** `reported_user_count` is nullable and the page renders `count not reported yet` instead
of `0`. "Never reported" and "reports zero users" are different facts, and the second is alarming.

**Decision (same change):** the mirror is rebuilt by queuing a user query only — `zkteco:roster-rebuild` and the
page's **Rebuild roster** button never queue a delete. Users the terminal holds but the ERP does not are surfaced as
orphans for an operator to review one at a time.

**Why:** the 1200+ were people who may still be punching. A mirror defect is not authorisation to purge a terminal.

See [`DEVICE_USER_SYNC.md`](DEVICE_USER_SYNC.md) §4.1a, §4.1b, §7.

---

## 2026-12-08 — Supersedes "Reconcile is gated on the device's own user count"

**Correction:** the entry above is wrong on two counts, and the commit that implemented it (`8134373`) shipped a
false number to the page plus an unsound guard.

**What the declared `count` actually is:** one packet's row count, not the terminal's roster size. The reply is
paginated (`packcnt`/`packidx`, and `accumulatePacketRows()` exists for exactly that), so a 1200-user terminal sends
packets of ~128. Storing that as `reported_user_count` produced `128 on device (-489)` — wrong in magnitude *and*
sign, since the terminal in fact held hundreds more users than the mirror.

**Why the guard was unsound, which is the serious part:** `mayReconcile()` compared parsed rows against that same
per-packet count. For a single 128-row packet from a 1200-user terminal, `parsed == expected == 128`, so the guard
returned **ok** and authorised soft-deleting the 1072 users not in the packet. A guard that permits the destruction
it exists to prevent is worse than no guard, because it looks safe.

**Decision:** drop the `count` comparison entirely rather than correct it — its semantics are unproven, and an
unproven value cannot gate a destructive operation. Reconcile is now gated on the parsed rows against the current
mirror, refusing a reply that would remove more than 20% of it (`RECONCILE_MIN_RATIO = 0.8`). That constant is not
new: it is the ERP directory prune guard, where an 85.8% sweep was the legitimate case and 128/617 = 20.7% is
plainly refused.

**Decision:** `reported_user_count` is renamed to `observed_user_high_water` and its values are cleared. The new
column holds the most distinct PINs ever parsed from one accumulated reply — a lower bound, and it only ever rises.
A smaller reply is a page, not evidence the roster shrank.

**Rejected:** keeping the stored `128` through the rename. It is a packet size; carrying it over would leave the
wrong number on screen until some later reply happened to be larger.

**Decision:** the page shows `617 in app · highest seen 1283` and **no delta**. Subtracting a lower bound from the
mirror is the arithmetic that produced `-489`, so the two facts are shown side by side and never combined.

**Decision:** `zkteco:re-push-legacy-names` (and the page button) deliberately bypasses the rename attempt cap. The
cap exists to stop an automatic loop; an operator asking again is a new decision. Rows with no ERP employee are
skipped — there is no name to converge to.

**Also corrected:** `DeviceSafeName::forZkteco()` fell back to `24` while `config/zkteco.php` defaulted to `40`, so a
call site that resolved config lazily silently got the short budget. The fallback now matches, and a test asserts it.

See [`DEVICE_USER_SYNC.md`](DEVICE_USER_SYNC.md) §4.1a, §4.1b.

---

## 2026-12-08 — An ingestion failure must never be a 5xx, and a rejected fingerprint must retry

**Decision (ACK contract):** a failure *during ingestion* is logged and acknowledged, never returned as a 5xx.
`handleCdataPost` guards each ingest block, `ingestAccessEvents` guards each `recordFromAccessEvent`, and `cdata()`
carries a last-resort catch that logs `zkteco.cdata_unhandled_exception` and still acks.

**Why:** a 5xx is the one response that guarantees the terminal retries the same batch. `ingestAccessEvents` upserts
the events *and then* projects them into `new_attendance_requests`; a row that threw ended the request after the
events were stored, so the device replayed the batch forever while the data was already saved. The terminal was stuck
"delivering access data" that had in fact arrived.

**Rejected:** acknowledging everything unconditionally. `ERROR` is what makes the device re-send a batch we could
not parse at all, so that contract is preserved untouched — the guards wrap the *downstream projectors*, not the
parse. A test pins `ERROR` on an unparseable `tabledata` reply specifically so a future guard cannot quietly swallow
it.

**Only safe because raw logs are kept:** the body is written before processing and `body_purged_at` is set only on
success, so an acknowledged-but-unprojected batch is replayable via `zkteco:repair-attendance-requests`. If the body
were purged on receipt, this decision would be wrong.

**Decision (fallthroughs):** `queryData`'s non-transaction tail and `fdata` now echo `sessionCookieHeaders()`.

**Why:** they were the last two upload acks returning a bare body — the same oversight that previously made rtlog
uploads loop.

**Decision (fingerprint):** an already-exists rejection of `AccessControl/FingerPrint/SetUp` enqueues
`FingerPrint/Delete` and then the same `SetUp`, reusing the `fingerData` from the command already sent.

**Why:** the generic branch read `UserInfo.name`, which a fingerprint payload does not carry, so it returned early
and nothing was retried — a fingerprint that failed once could never land. Faces already had the equivalent
`FDSetUp` → `FDModify` conversion; fingerprints had nothing.

**Still unproven:** that a `fingerData` blob is portable between units. The fallback removes one known rejection
cause and nothing more. A hardware test decides it, and until then the docs and panel say "unproven".

**Decision (panel):** a failed peer renders the device's own `result_message`/`error` as visible text, not a
`title` tooltip.

**Why:** a hover-only reason is invisible, which made "rejected by the terminal" indistinguishable from "never sent".

See [`ZKTECO_ACCESS_CONTROL.md`](ZKTECO_ACCESS_CONTROL.md), [`HIKVISION_PUSH_SDK.md`](HIKVISION_PUSH_SDK.md),
[`DEVICE_USER_SYNC.md`](DEVICE_USER_SYNC.md) §4.3a.

## Operator-captured faces are stored as templates, not pushed inline

**Context:** A face could only originate on a Hikvision terminal and then be harvested from it, and harvest
is blocked because the terminal returns a `faceURL` this push-only app cannot fetch. The app already knew how
to push a JPEG, but nothing could produce one.

**Decision:** the device-user-sync page captures a face from the operator's own camera (`getUserMedia`),
stores it in `device_user_templates` as `vendor=hikvision, credential_type=face, template_format=jpeg` with
`source_device_id` null, and pushes it through the existing `HikvisionUserSyncAdapter` → `face_setup` path.

Rejected alternatives: a separate "capture and push" code path (duplicates queue logic and would drift); a
local helper agent (unnecessary — the browser already has the camera, unlike a fingerprint scanner); storing
the image in a Livewire property (re-serialised on every round trip).

**Consequences:** Hikvision only — a ZKTeco face is a device-bound template, so a run with no approved
Hikvision target is refused rather than half-applied. `source_device_id` null is rendered as `captured in
app`, distinct from harvested. Re-capture replaces the row (`updateOrCreate`) and re-queues, because
`syncEmployee()` bypasses the incremental filter that would otherwise treat the person as already present.
An acked upload is still not proof the terminal can match the face; the operator verifies on the device.

**Superseded:** nothing.

**Not decided here:** harvesting faces (needs outbound access to the terminal, still unsolved) and any
fingerprint capture (needs a vendor SDK bridge and produces device-bound templates).

Co-authored-by: CommandCodeBot <noreply@commandcode.ai>

## Diagnose delivery from the app, and record the answer we gave

**Context:** Attendance stopped arriving from the one ZKTeco terminal. Every useful fact lived on a Plesk
VM reachable only by SSH, which the operator does not have during an incident. Worse, the evidence that
would have named the cause was never written down: `zkteco_raw_logs` stored the request and not our
response, an upload that parsed to zero events returned success silently, and four separate conditions in
`recordFromAccessEvent()` discarded a stored punch without a word.

**Decision:** a read-only `/admin/diagnostics` page (Delivery, Ingestion, log tail) plus the three missing
signals — `response_status`/`response_preview` columns written by `LogAdmsResponse` middleware on the whole
`/iclock` group, a `zkteco.rtlog_parsed_zero` warning, and a `zkteco.attendance_skip` line naming the
reason. Device registration is now guarded, because it runs before ingestion and a 5xx there is the one
response that makes a terminal retry the same body forever.

**Rejected alternatives:** shelling into production (not available), a raw SQL console in the browser
(unbounded, and writes are exactly what a broken device does not need), reading the whole log file
(`file()` on a live Laravel log is how a diagnostic becomes an outage — it is `fseek`-tail-bounded to
512 KB and masked instead).

**Consequences:** `php artisan migrate --force` must run before the response columns exist; until then the
page states that rather than failing. The page is additive and read-only, so removing the route returns the
app to its previous behaviour. `processed_at IS NULL` with a non-empty body is now the canonical
"arrived and produced nothing" signal, which is the cheapest existing fact that distinguishes a stalled
terminal from a broken parser.

**Superseded:** nothing.

**Not decided here:** any automatic repair from the page. Requeue, purge and replay stay on their existing
commands, because a diagnostic that mutates device state is no longer a diagnostic.

Co-authored-by: CommandCodeBot <noreply@commandcode.ai>
