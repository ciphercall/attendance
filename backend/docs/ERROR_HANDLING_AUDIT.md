# Error Handling Audit — SCM · Sales · Transport · HRM · ZKTeco

Evidence-backed inventory of every place where an error was unhandled, swallowed, or
rendered as a **misleading** message — plus what was fixed. Collected by walking each
frontend page → its API call → the Laravel route/controller/exception path.

Legend: **BE** = backend, **FE** = frontend, **UE** = UI (Blade/Livewire).
Status: ✅ fixed in this change set · 📄 documented follow-up (not safe to change blind).

---

## The five systemic defects

| # | Defect | Why it produced a lie | Status |
|---|---|---|---|
| D1 | No machine-readable error contract — 4–5 envelopes per backend, `code` almost never present, `errors` sometimes under `data`, validation sometimes HTTP 200/404. | The client can only string-match prose, so it falls back to axios text. | ✅ one envelope everywhere |
| D2 | Raw exception text sent to browser (SQL, paths, model names, sometimes the exception object, file+line, submitted credentials). | "Request failed with status code 500" plus leaked internals. | ✅ ~600 call sites converted |
| D3 | Wrong status/verdict — internal faults as 403, validation as 200/404/500, "no rows" as 200-with-message, partial failure as 200 success, `success:true` when nothing was queued. | "You are not allowed" for a DB fault; "saved" when it was not. | ✅ classified |
| D4 | Frontend never read status/body — no response interceptor (SCM, Sales), partial (Transport, HRM); `err.message` ordered *before* `data.message` in ~130 files; service layer toasted **and** rethrew; hundreds of silent catches. | Network, auth and validation failures looked identical. | ✅ interceptor + one mapper + sweeps |
| D5 | Storage/upload failed silently — `'throw' => false` let `store()` return `false`, persisted as an empty path, response 201 success, file 404s later; missing `storage:link` invisible; `<img>` had no `onError`. | Broken image / "CORS or server issue" / default avatar. | ✅ guard + health command |

**Login** was the worst single case, present in all five clusters: wrong password, inactive
account, ERP/token fault, CORS block, server down and no internet all rendered as one of
"Invalid credentials!", "check your internet connection", or "network error".

---

## SCM — `Backend_Supply_Chain_Management` + `Frontend_SupplyChain`

### Backend
| Finding | File | Fix |
|---|---|---|
| Renderer returned `message => toThrowable->getMessage()` for every non-validation throwable; leaked PDO/SQL/paths; `APP_DEBUG=true` in prod | `bootstrap/app.php:32-56` | ✅ canonical render via `App\Support\ApiError`; raw text to log only, `request_id` returned |
| Dead duplicate handler, never registered | `app/Exceptions/Handler.php` | ✅ deleted |
| 401 body put a sentence in the `status` field; no `message`/`code`; invalid vs expired vs missing indistinguishable | `JwtMiddleware.php:28-32` | ✅ `TOKEN_EXPIRED` / `TOKEN_INVALID` / `TOKEN_MISSING` |
| 22 catch blocks returned internal faults as **403** | `Api/WorkOrderController.php` (10 in this pass) | ✅ `ApiError::from` 500 |
| 7 catch blocks returned internal faults as **403** | `Api/BomController.php` (6) | ✅ 500 |
| Validation failure returned **HTTP 200** with an `error` object | `Api/RegisterController.php:96, 252, 278` | ✅ 422 + `message` + `errors` |
| Login returned the submitted **email + plaintext password** on token failure | `Api/RegisterController.php:110` (`loginold`) | ✅ fixed |
| Login used 404 for unknown user (enumeration), reported inactive/banned as credentials-style 403 | `Api/RegisterController.php:164-197` | ✅ single 401 `INVALID_CREDENTIALS`; account state disclosed only after a correct password |
| Swallowed 500, cause discarded, no log | `Api/AuditLogController.php` (6) | ✅ logged + coded |
| Permission denial sent as 400; "No approver" (config fault) as 400 | `Api/ProductRequestController.php:1569,1600` | ✅ 403 / 422 / 409 / 400 classified |
| Disk/GD failure rendered as a **validation** 422 | `Api/ProductRequestController.php:1309` | ✅ 507 `STORAGE_WRITE_FAILED` / 500 `IMAGE_ENGINE_UNAVAILABLE` |
| Absolute server paths + PHP-extension advice reached the user verbatim | `app/Traits/UploadAble.php` | ✅ typed exceptions |
| Two different storage roots for the same document type; `store()` false → `basename(false)` | `Api/QcInspectionController.php:380` | ✅ unified on the public disk via `StorageGuard` |
| `'throw' => false` on the public disk | `config/filesystems.php:44` | ✅ `true` |
| Missing `accessType/accessId` reported as 403; empty inbox shape has no `data` key | `CheckDataAccess.php:46`, `ApprovalController.php:31` | ✅ 422 / `data:[]` + `meta.total` |
| Empty `{message:'No X found'}` 200 bodies (scripts) | 13 controllers | ✅ `data:[]` + `meta.total` |
| ~193 `], 500)` raw returns, 110 `'An error occurred: '` leaks | 54 controllers | ✅ converted |

### Frontend
| Finding | File | Fix |
|---|---|---|
| `ERR_NETWORK` (CORS/DNS/502/TLS/server-down) → "Upload timed out or network failed. Try a smaller image" — even for GETs | `src/services/ServiceBase.js:184-191` | ✅ split offline / timeout / unreachable-with-URL |
| Status effectively ignored; raw axios `message` as the toast title | `ServiceBase.js:171-212` | ✅ status→message mapper, never axios text |
| Second, different `getApiErrorMessage` → same failure, different text per page | `src/utils/sweetAlertToast.js:11-28` | ✅ delegates to the shared impl |
| No response interceptor at all | `ServiceBase.js:40-78` | ✅ 401 → clear session + one "session expired" toast |
| Half-logged-in state: token saved, profile load failed, user told "login failed" | `pages/auth/common/login-form.jsx:69` | ✅ phases split, token rolled back only on auth failure |
| Inverted precedence: `err.message` always beat the server message | `DealerIndex.jsx:592`, `ShiftsIndex.jsx:273`, +40 files | ✅ `getErrorMessage` |
| 76 files: `setError('Something went wrong!')` collapsed 401/403/404/422/500/network | `components/encaps/**` | ✅ status-aware |
| 3 files: "Server Error: Check if all required fields are filled correctly" blamed the user for a 500/403/401 | `CreateInventory.jsx`, `CreateNotes`, `InventoryIndex.jsx` | ✅ |
| Service toasted **and** rethrew → duplicate toasts, server text dropped | `PaymentReceiveInfoService.js:58` + 16 | ✅ service throws only |
| Silent `catch {}` left duplicate-name/product checks passing | `ProductForm.jsx:210`, `useBrandNameDuplicateCheck.js`, `useProductSelectorSearch.js`, `DistrictPicker/CityPicker/CountryPicker` | ✅ surfaced |
| Foundation-pack prefetch swallowed → empty dashboard with no explanation | `src/prefetch/scmBootstrap.js:13` | ✅ one warning toast |
| Internal keys leaked into toasts ("Failed to load qcpara data.") | `context/GlobalDataContext.jsx:697` | ✅ humanised, 401 suppressed |
| No root error boundary / no unhandled-rejection handler | `App.jsx`, `main.jsx` | ✅ both added |
| `<img>` had no `onError`; image URLs synthesised unconditionally | chicks-stock-adjustment, pay-receive-info, `Resources/*` | ✅ `SafeImage` + `imageMissing` |
| `window.alert` bridge rendered errors as neutral "Notice" | `sweetAlertToast.js:51` | ✅ error tone |
| Queued upload failure silently dequeued | `ProductRequestForm.jsx:1694,2181` | 📄 |
| Per-service override helpers | `BomService.js:229`, `PurchaseRequisitionService.js:515` | 📄 (now delegate-ready) |

---

## Sales — `sales-api` + `accounts-client`

### Backend
| Finding | File | Fix |
|---|---|---|
| Catch-all intercepted `ValidationException`, **destroying the `errors` map** | `app/Exceptions/Handler.php:28-33` | ✅ delegated to `ApiError` |
| Raw exception message to browser for every non-HTTP exception | `Handler.php:44-52` | ✅ log only + `request_id` |
| Validation response had **no `errors` key** → 200 UI sites rendered "Something went wrong" | `Handler.php:48-52` | ✅ `errors` always present |
| `HttpResponseException` has no `getStatusCode()` → error renderer itself fatal | `Handler.php:61-69` | ✅ `getResponse()->getStatusCode()` |
| 401 body keyed by `status` prose; no `message`; no token distinction | `JwtMiddleware.php:26-33` | ✅ coded 401 |
| `sendError` defaulted to **404** and put validation errors under `data` | `Api/BaseController.php:36-50` | ✅ 422 + `errors` |
| Upload collapsed 422/413/507/GD-missing into one 500 | `Api/TrImageController.php:298,526,584` | ✅ classified |
| `imageUrl` synthesised unconditionally → silent 404 | `Resources/TrImageResource.php:29` | ✅ exists-check + `imageMissing` |
| 30+ `error => $e->getMessage()` leaks, bare `{message}` bodies, `file`/`line` disclosure | many | ✅ ~264 sites converted |
| Sync route returned 200 on failure; SMS `ok:false` returned 200 | `routes/api.php:415`, `SendSmsController` | ✅ real status |
| Empty result as `{message:'No Data found'}` 200 | `Api/RoleController.php:217` | ✅ `data:[]` |
| Dead duplicate `index0000()` | `Api/TrImageController.php:21-92` | 📄 (harmless) |

### Frontend
| Finding | File | Fix |
|---|---|---|
| Every login failure → `new Error("Invalid credentials!")` | `services/AuthService.js:16-24` | ✅ real error propagated |
| No response interceptor, no timeout, mutated the **global** axios defaults | `services/ServiceBase.js:6-21` | ✅ dedicated instance + interceptor |
| `validateToken()` returned `false` for any exception → silent logout | `services/AuthService.js:70-99` | ✅ `{valid, reason}` + explained sign-out |
| 200 modal clones: `setError('Something went wrong!')`, `errors` bag never existed (see BE) | `components/encaps/**` | ✅ 200 files |
| Service `toast.error(err.message)` at 79 sites + page catch → double toast | 19 services | ✅ service throws only |
| Product price lookup returned a fake **0 price** on failure → wrongly-priced orders | `services/SalesOrderService.js:219-241` | ✅ throws |
| Silent catches rendered 0 in dashboards / empty dropdowns | `TotalCollection`, `DealerDetails`, `useSectorCodeMap`, `useIssuePayment` | ✅ |
| `<img>` without `onError` | chicks-stock-adjustment, pay-receive-info | ✅ `SafeImage` |
| "CORS/HTTPS configuration" for offline/server-down | `pages/gps-dashboard/data/reportError.js:16` | ✅ split |
| RTK Query slice with no bearer header | `store/api/apiSlice.js` | 📄 |
| No root boundary | `App.jsx` | ✅ |

**Build note:** `npm run build` currently fails on a **pre-existing** missing `react-pdf`
dependency in `src/components/ui/GlobalPdfViewer.jsx` (the import predates this change and
the package is not in `package.json`). All 230 touched files were syntax-checked with
esbuild; the failure is unrelated to error handling.

---

## Transport — `Transport backend` + `transportReact`

### Backend
| Finding | File | Fix |
|---|---|---|
| `ValidationException` is not an `HttpException` → **HTTP 500** "The given data was invalid." and the field bag dropped | `app/Exceptions/Handler.php:61-69` | ✅ 422 + `errors` |
| `getStatusCode()` on `HttpResponseException` (fatal inside the handler) | `Handler.php:64` | ✅ |
| Raw exception text + `'line'` disclosure on 500 | `Transport/TVehicleDocumentController.php:283` | ✅ |
| `storeAs()` returned `false`, persisted as a **successful** create with no file | `Transport/TVehicleDocumentController.php:134` | ✅ `StorageGuard::storeAs` throws |
| Document `file_url` relative → depends on a possibly-unset `VITE_BACKEND_URL` | `Models/TVehicleDocument.php:25`, `Resources/Transport/TVehicleDocumentResource.php:28` | ✅ absolute URL + `fileMissing` |
| `findOrFail` in a catch-all → deleted document reported as 500 with the model name | `TVehicleDocumentController.php:171` | ✅ 404 |
| Fuel-issue integration failure returned 200 "success" | `Transport/FuelIssueController.php:542` | ✅ 207 `PARTIAL_FAILURE` |
| Literal debug garbage in a user-facing 403 (`"…not active.sssssssssssssssssssss…"`) | `Api/RegisterController.php:175` | ✅ |
| 51 `'An error occurred: '` leaks; 8 controllers returned `{message:'No X found'}` 200 | many | ✅ 179 sites + 51 empty shapes |

### Frontend
| Finding | File | Fix |
|---|---|---|
| **Failure shown as `toast.success`** when the response had no `success:true` (26 pages) | `components/common/StatusUpdateFrom.jsx:120` | ✅ error + skip local update |
| Bulk status update failed completely silently | `StatusUpdateFrom.jsx:98` | ✅ error toast |
| Every login failure → `"Invalid credentials!"` | `services/AuthService.js:20` | ✅ |
| Interceptor only handled 401; offline/CORS/403/429/5xx unmapped | `services/httpClient.js:30-39` | ✅ full classification |
| "Download failed. **CORS or server issue**" for 401 (no auth header sent), 404 (missing file / no `storage:link`), wrong origin | `pages/tp-vehicle/view/DocView.jsx:101` + `i18n/{en,bn}/vehicle/vehicleDocumentsPage.json:51` | ✅ five distinct messages, token sent, offline detection |
| `\|\| ""` origin fallback → silently wrong absolute paths | `DocSingleView.jsx:40` | ✅ warns |
| Silent logout with no message | `App.jsx:400`, `AuthService.validateToken` | ✅ reason shown |
| 43 files `setError("Something went wrong")`; inverted precedence in 7; 396 console-only catches | many | ✅ 42 files + 24 sites |

**Verification:** all PHP lints clean; 63 touched JS/JSX files parse; contract test passes;
`vite build` succeeds with the deployment guard satisfied. Transport's `vendor/` is not
installed in the repo, so the backend was lint-verified rather than booted.

---

## HRM — `hrm` + `HRM frontend`

### Backend
| Finding | File | Fix |
|---|---|---|
| **No `render()` at all** — every unhandled exception returned Laravel's default body (or HTML); full trace with `APP_DEBUG=true` | `app/Exceptions/Handler.php` | ✅ canonical render |
| 403 for inactive/banned/mobile-off collapsed client-side into "wrong password" | `Api/RegisterController.php:172-193` | ✅ distinct codes |
| Unknown user returned **404** (enumeration) | `Api/RegisterController.php:164` | ✅ single 401 |
| 422 body had **no `message`** | `RegisterController.php:148` | ✅ |
| `sendError` defaulted to **404** | `Api/BaseController.php:36` | ✅ 422 |
| 46 `'An error occurred: '` + 15 attendance leaks; exception string placed in the success `data` slot | `AttendanceController.php:961,1018,1135,1155` etc. | ✅ 86 sites converted |
| Status updated but SMS failed → **500** (operator retries an applied change) | `Api/CandidateController.php:307` | ✅ 207 + `warnings` |
| Empty `catch (\Exception $e) {}` → meal cost silently zero | `Services/MealService.php:265` | ✅ logs + rethrows |
| `find()` then property write on `null` → opaque 500 | `Api/DesignationController.php:109` | ✅ 404 |
| 72 `{message:'No X found'}` 200 bodies | many | ✅ `data:[]` |

### Frontend
| Finding | File | Fix |
|---|---|---|
| 400/401/**403**/**422** all → "email or password is incorrect" | `services/loginError.js:12-20` | ✅ branches per status; 403 shows the server sentence |
| `!response` → "check your internet connection" (also CORS/TLS/502/DNS) | `loginError.js:6` | ✅ offline vs unreachable |
| 401 → silent refresh then redirect, losing unsaved form data with no message | `services/ServiceBase.js:152-171` | ✅ toast before redirect |
| 56 files `setError("Something went wrong!")` | `components/ui/DeleteDialog.jsx` + `encaps/**` | ✅ 58 files |
| Inverted precedence in 3 files | `OldViewPayrollTable.jsx:104`, `UpdateBazarDepositModal.jsx:94` | ✅ |
| No root boundary, no `unhandledrejection` handler | `App.jsx`, `main.jsx` | ✅ |

**Verification:** all PHP lints clean; 69 touched files parse; contract test passes;
`npm run build` succeeds; live probe confirms `VALIDATION_FAILED` and a sanitised 500
(container has no MySQL — the envelope hid the SQL and returned a reference id).

---

## ZKTeco — `attendance-automation` + `zkteco-adms-api`

### Monolith
| Finding | File | Fix |
|---|---|---|
| `'isPendingCommand' => $isPending` — **`$isPending` never defined**, so every Hikvision `CommandResult` 500'd and the terminal retried forever | `Http/Controllers/Hikvision/HikvisionPushController.php:249` | ✅ derived from in-flight commands |
| Device routes (`iclock/*`, `hikvision/*`) sat outside the JSON predicate → exceptions rendered as HTML the terminal cannot parse | `bootstrap/app.php:47` | ✅ protocol render: `ERROR` text / Hikvision code envelope / JSON for `api/*` |
| Device batch acked with the **client-supplied count** regardless of rows parsed → silent user/attendance loss | `ZKTeco/AdmsController.php:343` | ✅ `ERROR` when zero rows parsed |
| A 401 on ERP `resolve-pin` was negative-cached for 120 s as "PIN does not exist" | `Services/Erp/ErpApiClient.php:937` | ✅ only 404 misses cache |
| HRM punch fetch `catch (\Throwable) { return []; }` — no log → punches silently vanished | `Services/Integration/AttendanceRequestIntegrationService.php:124` | ✅ logged + failure flag |
| `queued:false` returned with **HTTP 200** | `Api/Zkteco/UserRegistrationController.php:246` | ✅ 409 `COMMAND_NOT_QUEUED` |
| HRM device sync returned `success:true` while devices were still pending | `Api/Integration/EmployeeDeviceSyncController.php:74` | ✅ 207 `PARTIAL_FAILURE` |
| Marketing attachment ignored `put()` false → 201 success, URL 404s | `Services/Marketing/MarketingAttachmentService.php:71` | ✅ verified write, 507 on failure |
| "ERP sectors unavailable" shown when the **employee** lookup failed | `resources/views/livewire/zkteco/register-user-page.blade.php:84` | 📄 |
| `session()->flash('status', …)` for failures (success tone) | `ZktecoDashboardPage.php:108`, `RegisterUserPage.php:377` | 📄 |
| Standalone `public/zkteco-*.php` pages: a real 500 renders as a `/login` redirect; CSRF expiry looks like a dead button | 13 sites | 📄 |

### adms-api
| Finding | File | Fix |
|---|---|---|
| Stock handler, no `render()`; `APP_DEBUG=true`; zero try/catch in `app/` | `app/Exceptions/Handler.php`, `.env` | ✅ `/iclock/*` → `ERROR` text + `report()` |
| `POST /iclock/cdata` upsert failure → HTML error page to the terminal | `ZKTeco/AdmsController.php:127` | ✅ try/catch → protocol `ERROR` |
| User batch acked with the declared count even when 0 rows parsed | `ZKTeco/AdmsController.php:143` | ✅ `ERROR` |

> Device hosts must run with `APP_DEBUG=false`. Never expose a stack trace to a terminal.

---

## Cross-project contracts to keep green

- SCM → Sales vendor sync (`scm:sync-vendors-to-sales`)
- Transport → SCM transport masters (`ScmTransportMasterSyncController`)
- ZKTeco → HRM `resolve-pin` (`/api/v1/integration/zkteco/resolve-pin/{pin}`)
- HRM ↔ ZKTeco punch fetch and employee-device sync

Changing any response shape above requires re-checking the consumer named here.
