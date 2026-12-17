# Error handling — the contract

Every API response in this workspace uses **one** error envelope, and every frontend reads
it through **one** helper. This is the reference for both sides.

## 1. The envelope

```json
// success
{ "success": true, "data": ..., "message": "optional", "meta": { "total": 0 } }

// error — the HTTP status is authoritative
{ "success": false, "code": "MACHINE_CODE", "message": "one human sentence",
  "errors": { "field": ["msg"] }, "request_id": "..." }
```

Rules:

- `errors` is **always** the field-bag key. Validation failure is **always 422** and
  `message` holds a summary (the first field message).
- An empty collection is **200** with `data: []` and `meta.total: 0` — never a
  message-only body, so "no rows" is distinguishable from a swallowed failure.
- A downstream step that failed after the primary operation succeeded is **207** with
  `code: "PARTIAL_FAILURE"` and `meta.warnings[]`.
- Unexpected throwables are **500** `code: "SERVER_ERROR"`; the raw exception goes to the
  **log only** and a `request_id` is returned so a support ticket can be tied to it.
- Never return the exception object, `file`/`line`, SQL, absolute paths, or submitted
  credentials.

## 2. Codes

| Code | HTTP | Meaning |
|---|---|---|
| `VALIDATION_FAILED` | 422 | Field errors in `errors` |
| `INVALID_CREDENTIALS` | 401 | Wrong email/password (never distinguishes which) |
| `ACCOUNT_INACTIVE`, `ACCOUNT_BANNED`, `MOBILE_ACCESS_DISABLED` | 403 | Correct password, account not allowed — send the sentence |
| `UNAUTHENTICATED`, `TOKEN_EXPIRED`, `TOKEN_INVALID`, `TOKEN_MISSING` | 401 | Session gone; refresh or re-login |
| `FORBIDDEN` | 403 | Real authorization denial |
| `NOT_FOUND` | 404 | Record/endpoint missing |
| `CONFLICT` | 409 | State conflict, already done, still referenced |
| `RATE_LIMITED` | 429 | Throttled |
| `PAYLOAD_TOO_LARGE` | 413 | Upload exceeds limit |
| `STORAGE_WRITE_FAILED`, `STORAGE_UNLINKED` | 507 | Disk/permission/`storage:link` problem — not the user's fault |
| `IMAGE_ENGINE_UNAVAILABLE` | 500 | GD/WebP missing in the image build |
| `UPSTREAM_UNAVAILABLE` | 502 | A dependency (ERP/SCM/HRM) is unreachable |
| `PARTIAL_FAILURE` | 207 | Primary op done, a downstream step failed |
| `SERVER_ERROR` | 500 | Unexpected; correlate by `request_id` |

## 3. Backend usage

```php
use App\Support\ApiError;

// inside a catch:
return ApiError::from($e, 'VEHICLE_DOCUMENT_UPDATE_FAILED',
    'The vehicle document could not be updated. Please try again.');

return ApiError::validation($e);            // 422 + errors
return ApiError::notFound('...');           // 404
return ApiError::forbidden();               // 403
return ApiError::conflict('CODE', '...');   // 409
return ApiError::storage($e);               // 507 (logs $e)
return ApiError::partial([['code' => 'SMS_SEND_FAILED', 'message' => '...']]);
```

The global render hook already maps `ValidationException`, `AuthenticationException`,
`ModelNotFoundException`, `HttpResponseException`, `HttpExceptionInterface` and any other
`Throwable`, so a controller that does nothing still returns the envelope. Explicit
`ApiError::from(...)` is for cases where the **code/message** should be more specific than
the generic mapping.

Storage:

```php
use App\Support\StorageGuard;

StorageGuard::store($file, 'folder');          // throws STORAGE_* instead of returning false
StorageGuard::storeAs($file, 'dir', 'name.pdf');
StorageGuard::exists($path);                    // false when the link/file is gone
```

`php artisan storage:health` (also `GET /health/storage`) verifies the link, writability and
a real write probe. Run it after every deploy; it is the answer to "why do images 404 /
why did the browser report CORS".

## 4. Frontend usage

One module per app: `src/lib/errorEnvelope.js`.

```js
import { describeError, getErrorMessage, getFieldErrors } from "@/lib/errorEnvelope";

const d = describeError(error, { action: "save the invoice" });
// d = { message, kind, status, code, fieldErrors, retryable, requestId, silent }

toast.error(getErrorMessage(error, "Could not save the invoice."));
const fields = getFieldErrors(error); // { qty: ["must be at least 1"] }
```

`kind` is one of `offline | timeout | unreachable | auth | forbidden | not_found |
conflict | validation | rate_limited | payload_too_large | storage | server | cancelled |
unknown`. Branch on `kind`, never on prose.

### Do / don't

- **Do** show `described.message` — it prefers the backend sentence, then the first field
  error, then a mapped status sentence.
- **Don't** show `error.message` for an HTTP error: axios sets it to
  `"Request failed with status code 500"`.
- **Don't** toast in a service layer. Services throw; the page decides how to present it.
  (A service that toasts *and* rethrows gives the user two different messages.)
- **Don't** `catch {}`. If a failure is genuinely ignorable, log it and say so in a comment.
- **Do** let the response interceptor handle 401 — it clears the session, emits
  `auth:unauthorized`, and toasts "session expired" **once**. Never toast it per page.
- **Do** distinguish "cannot reach the server" (`!error.response`) from a rejection. A CORS
  block, DNS failure, 502 and an offline laptop all arrive with no `response`; only
  `navigator.onLine === false` may be called "offline".

## 5. Login specifically

Split authenticate → load-profile. A failed profile load is **not** a failed login: the
token is valid, so keep the user signed in and tell them the profile did not load. Classify:

| Condition | Message |
|---|---|
| `!response` + offline | "You are offline. Reconnect and try again." |
| `!response` + online | "Cannot reach the API at `<baseUrl>` (down, DNS, or CORS origin not allowed)." |
| 401 | "Email or password is incorrect." |
| 403 | the backend sentence ("account disabled/banned") |
| 422 | first `errors.*` value |
| 429 | "Too many attempts. Wait a moment." |
| 5xx | "Sign-in service error (`request_id`)." |

## 6. Testing

Each frontend has `tests/unit/errorEnvelope.test.mjs` (node asserts, no runner deps) and an
npm script `test:error-envelope`. It locks the cases most likely to regress: validation
field text, 401, token expiry, 507 storage, 500 with reference, offline vs unreachable, and
key humanisation. Run it before any change to the mapper.
