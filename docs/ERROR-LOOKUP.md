# Error reference lookup

A customer sends the 32-character hex reference shown in the app/web error toast; the admin pastes it into
the lookup and sees exactly what failed. This file has two parts: **Before** (state when the work started,
read-only findings) and **After** (the feature).

## Before (findings, read-only)

### How the reference is generated today

- `app/Filters/RequestIdFilter.php` (a CI4 *required* filter, before and after): reads `X-Request-Id`, keeps it
  if `RequestId::sanitize()` accepts it, otherwise `RequestId::generate()`; stores it in the static
  `App\Libraries\RequestId`, copies it back onto the request header and echoes it as the `X-Request-Id`
  response header.
- `app/Libraries/RequestId.php`: `generate()` = `bin2hex(random_bytes(16))` (32 lowercase hex).
  `sanitize()` accepted **any** `[A-Za-z0-9._-]{8,64}` string, so a client id of another shape was echoed
  and stored as given (not one fixed shape, mixed case kept).
- `app/Enums/ErrorCode.php`: machine codes (`NOT_FOUND`, `VALIDATION_FAILED`, ...). It has no relation to the
  reference; code is the class of error, the reference is the single request.
- Error body: `ErrorBody::build()` returns the legacy keys plus `error: {code, message, fields, request_id}`.
  Built in two places only: `ApiExceptionHandler::render()` (every exception, also used by
  `BaseApiController::_remap` for `ApiException`) and `ErrorResponder::make()` (filters: auth 401/403,
  throttle 429, maintenance 503, `BaseApiController` error helper). `ApiExceptionHandler::fallback()` is the
  static last-resort 500 body and also carries the id.
- `ResponseDecorator` re-applies `X-Request-Id`, CORS and security headers on responses built outside the
  normal after-filter chain.
- `CorsFilter` already allowed and exposed `X-Request-Id` (preflight and normal responses). It did not allow
  `X-App-Version` / `X-Platform` / `X-Client`.

### Where it is logged

- `ApiExceptionHandler::render()` logs one line per exception:
  `log_message(level, '[{request_id}] [{status}] {class}: {message} in {file}:{line}')`, level `error` for 5xx,
  `info` for 4xx. The message goes through `LogRedactor::redact()` (Bearer tokens, JWTs, emails, long digit
  runs, 24+ hex, 32+ token-like strings, quoted SQL values; capped at 500 chars). Schema drift logs a
  `critical` line with the same id.
- Files: `writable/logs/log-YYYY-MM-DD.log` (threshold 4 in production = errors and above only; so **4xx
  lines (info) are not in the production log at all**), written through `RedactingFileHandler`.
- Filter-built errors (401/403/429/503 from `ErrorResponder::make`) wrote **no log line**.
- Access to the file requires file manager/SSH on the host; the HelioHost plan has no shell.

### Can an admin search it today?

No. `rg request_id|requestId ../wex-web/src/pages/admin` only shows the id being *displayed* next to an error
(orders, policy values). `AdminAuditLogsPage` filters by action/entity/user/date, and `audit_logs` never held a
request id (it records successful admin mutations, not failures). No endpoint looks a reference up, so the only
route was to grep the log file by hand, and for 4xx in production the line does not exist.

### Gaps this work closes

1. Client-generated id contract was loose (any 8-64 char string) and undocumented.
2. No persistent, searchable record; 4xx and filter errors invisible in production.
3. No admin screen/endpoint; no retention policy.

## After

### Client contract (headers every client sends)

| Header | Value | Notes |
|---|---|---|
| `X-Request-Id` | **32 hex characters, new for every request** (`bin2hex(random 16 bytes)`), any case | The API uses it when it matches `^[0-9a-fA-F]{32}$` (lowercased), otherwise it silently generates its own. Never echoed from raw header text. Echoed in the response header `X-Request-Id` and in `error.request_id` of every error body. Show exactly this value in the error toast. Re-sending the same id (a retry) is allowed: the first row is kept and `repeat_count` is bumped. |
| `X-App-Version` | e.g. `1.4.2+37`, max 20 chars of `[0-9A-Za-z._+-]` | Stored as `app_version`; anything else is dropped. |
| `X-Platform` | `android`, `ios`, `web` or `admin` | Anything else (and `X-Client: native`, which does not name the OS) is stored as `unknown`. |

CORS (`CorsFilter`) allows all three (and `X-Client`) as request headers and exposes `X-Request-Id`.

### What is recorded

One INSERT, after the response is decided, inside try/catch (a logging failure can never break a request).
Written from the two places that build error bodies (`ApiExceptionHandler::render`, `ErrorResponder::make`), so
validation, auth, 404, 429, 5xx, maintenance 503 and exceptions all share the same id.

| Status | Recorded when |
|---|---|
| any 5xx | always (also masked 500s: the stored message is the scrubbed real exception text) |
| 401, 403, 422 | only on paths under `auth/`, `orders`, `payment-proof`, `admin/orders`, `admin/payments` |
| everything else (404, 405, 409, 429, other 4xx, 2xx/3xx) | never |
| `health`, `ping`, `snapshots` | never, whatever the status |

Table `error_events` (migration `2026-12-17-000001_CreateErrorEventsTable`, additive, `down()` drops it):
`id, ref CHAR(32) UNIQUE, created_at (UTC), method, path, status, exception_class, safe_message (200),
user_id, app_version (20), platform, duration_ms, ip_hash (16 hex), repeat_count`. There is no column for
tokens, passwords, emails, bodies, headers, cookies, receipts, query strings or IPs, and a test pins the exact
column list. `path` is relative to `/api/v1`, query string dropped, numeric ids / slugs / order numbers / uuids
kept, secret-looking segments (JWT, 16+ hex, emails, 10+ digit numbers, long mixed tokens) become `[x]`.
`safe_message` passes `LogRedactor` plus URLs, `key=value` secrets, IBANs, IPv4/IPv6, 16+ hex.
`ip_hash` = first 16 hex of HMAC-SHA256(ip, `encryption.key` or `JWT_SECRET`).
`repeat_count` = how many extra times the same ref arrived after the first row (0 = once).

Sample row (fake data):

```
id=812 ref=a09bfd583c9c764b40736cfa157f2357 created_at=2026-12-02 14:31:07 method=POST
path=orders/WX-20261202-0042/payment-proof status=403 exception_class=ForbiddenException
safe_message="ليس لديك صلاحية لهذا الإجراء." user_id=17 app_version=1.4.2+37 platform=android
duration_ms=88 ip_hash=9f2c41d07ab3e655 repeat_count=0
```

### Retention

30 days. `php spark errors:prune` deletes in chunks of 500 until nothing older is left or its 20 s budget is used.
`cron:run` (`CronRunner`, task `errors:prune`) runs it at most once per UTC day (`errors_prune_day` in
`writable/cron_state.json`). Nothing to add to the Plesk task: the existing 5-minute `cron:run` covers it.

### Admin endpoints (admin only; staff and customers get 403; throttle 30/60)

`GET /api/v1/admin/error-events/{ref}`: `{ref}` is trimmed and lowercased; not 32 hex = 422
(`error.fields.ref`, Arabic message); no row = 404 `NOT_FOUND`
'لا يوجد سجل لهذا الرقم. غالبًا لم يصل الطلب إلى الخادم بسبب ضعف اتصال العميل أو أنه مرّ عليه أكثر من 30 يومًا.'
Each valid lookup (found or not) is audit-logged: action `error_lookup`, entity `error_event`, details
`{"ref": "...", "found": true|false}`.

```json
{"success": true, "message": "", "data": {
  "ref": "a09bfd583c9c764b40736cfa157f2357", "created_at": "2026-12-02T14:31:07Z", "method": "POST",
  "path": "orders/WX-20261202-0042/payment-proof", "status": 403, "exception_class": "ForbiddenException",
  "safe_message": "ليس لديك صلاحية لهذا الإجراء.", "user": {"id": 17, "name": "أحمد"},
  "app_version": "1.4.2+37", "platform": "android", "duration_ms": 88, "repeat_count": 0,
  "hint_ar": "العميل ليس صاحب هذا الطلب أو لا يملك الصلاحية."}}
```

`GET /api/v1/admin/error-events?status=&endpoint=&date_from=&date_to=&app_version=&platform=&cursor=&limit=`:
newest first, `limit` 1-50 (default 20), same item shape in `data[]`,
`meta: {limit, next_cursor, has_more}` (the cursor is bound to the filters; a cursor with other filters = 422).

Hints (`app/Language/ar/ErrorLookup.php`, class `App\Libraries\ErrorHint`): 401 session expired, 403 not the
owner / no permission, 404 and 422 bad data or missing item, 409 conflict with order/stock state, 429 too many
attempts, 503 maintenance, 5xx 'مشكلة في الخادم. راجع ملف السجل بهذا الرقم.', `DatabaseException` database
hint, `MailUnavailableException` mail hint.

Contract: `docs/contracts/error-event.json` (strict, `additionalProperties: false`); OpenAPI: `docs/openapi.yaml`.

### Production steps

1. Deploy the package, then run the migration through the upgrade request
   (`POST /api/v1/internal/upgrade`, docs/DEPLOY_HELIOHOST.md). Until it runs, error rows are silently
   skipped (the write is wrapped in try/catch) and the lookup endpoints answer 500 `SCHEMA_OUTDATED` for admins.
2. Nothing to schedule: the 5-minute `cron:run` prunes once a day. Manual: `php spark errors:prune`.
3. Clients start sending `X-Request-Id` / `X-App-Version` / `X-Platform`.
4. Lookup misses are normal: the request never reached PHP (weak connection), the status was not recorded by the
   rules above (e.g. 404/409/429), or the row is older than 30 days.
