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

(filled in below once the feature is complete)
