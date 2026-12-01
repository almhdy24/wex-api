# Store features API (Phase 1.4)

All errors use `{error:{code,message,fields,request_id}}`. Amounts are whole SDG; no AED is ever returned. Arabic copy lives in `app/Language/ar/Store.php`.

| Endpoint | Auth | Notes |
|---|---|---|
| GET/POST `/wishlist`, DELETE `/wishlist/{product_id}` | customer | idempotent add/remove, max 200, scoped to caller (addressed by product id, no foreign row ids) |
| GET/POST `/alerts`, DELETE `/alerts/{id}` | customer | `type` = `back_in_stock` or `price_drop` (`target_price` whole SDG, optional); one row per user+product+type; delete is owner-only (404 otherwise) |
| POST `/coupons/validate` | customer | body: `code`, `items`, `order_type?`, `shipping_zone_id?`; returns the quote with the coupon applied; 422 `fields.coupon_code` when not usable; throttled 20/min |
| POST `/cart/quote` | public | optional `coupon_code` -> `coupon:{valid,code,type,discount_sdg,message}` and `coupon_discount_sdg`; the per-user limit is only enforced at order time (anonymous) |
| POST `/orders` | customer | optional `coupon_code`, `customer_notes` (sanitised, max 500), `Idempotency-Key` header (8-64 chars `[A-Za-z0-9_-]`, unique per user; replay returns the original order) |
| GET `/app-config` | public | cacheable (60 s, ETag); no secrets |
| GET `/health` | public | 204, empty body, no DB access (app probe) |
| GET `/health/status` | public | `{status:"ok"}` or 503 `{status:"degraded"}`; one DB round trip |
| GET/POST/PATCH/DELETE `/admin/coupons[/{id}]` | admin | code unique, normalised to upper case; delete refused (409) once redeemed: deactivate instead |

## Coupon money rules
`min_total` is compared with the cart subtotal (before discounts). The discount applies to the payable amount after the app discount and never takes it to zero:
`total = roundUp(subtotal - app_discount - coupon_discount + delivery_fee, step)`. Order fields: `discount_sdg` (app discount, unchanged), `coupon_code`, `coupon_discount_sdg`.
Redemption happens inside the order transaction: a conditional `UPDATE coupons SET used_count = used_count + 1 WHERE ... used_count < max_uses` takes the row write lock, then window, min total and per-user count are checked; a rollback gives the use back. Cancelled or expired orders release the use once (`coupon_redemptions.released_at`).

## Alerts
Dispatch runs (a) after admin product update/stock change and (b) in the cron task `alerts:sweep` (covers stock returned by cancellations/expiry). Each alert is claimed with `UPDATE ... WHERE notified_at IS NULL`, so it notifies once even if both run together. Re-creating an alert re-arms it.

## Settings keys (PATCH /admin/settings, admin only)
`min_supported_version`, `latest_version` (x.y.z, min <= latest), `maintenance_enabled`, `maintenance_message_ar` (<=200), `store_hours` (JSON `{"1":{"open":"09:00","close":"21:00"},"5":null}`, ISO weekdays), `feature_flags` (JSON of booleans; known: wishlist, alerts, coupons, compare, reorder), `policy_url_privacy|terms|returns|delivery|delete_account|contact` (`/path` or https; defaults are the web pages `<site>/privacy|terms|returns|delivery|delete-account|contact`), `store_url` (https or empty; empty = app hides the update button), plus existing `lock_hours` (price_lock_hours), `shop_whatsapp` (whatsapp_number).

## Reviewer account (store review sign-in)
Setting `reviewer_account` = `{enabled, email, code}` through PATCH /admin/settings. Off by default. The code (10-64 chars) is stored only as a password hash and is masked as `code_set` on read; omit `code` to keep it. When enabled, `POST /auth/email/verify` with that exact email and code skips the OTP check; no OTP mail is sent for that email. Rules: customer role only (staff/admin emails rejected at config time and at login), 5 failed codes per 15 minutes lock the email (429), every success and failure is written to the audit log (`reviewer_login`, `reviewer_login_failed`), never exposed in /app-config or /shop. A new reviewer user must send a `name` once like any new customer. Disable it after review. Orders placed by this account are real orders.

## Migrations (additive, down() provided, existence pre-checks)
`2026-12-02-000001` wishlist_items, `-000002` product_alerts, `-000003` coupons, coupon_redemptions and orders.coupon_id/coupon_code/coupon_discount_sdg.

## Account deletion and data rights (Phase 1.5)
| Endpoint | Auth | Notes |
|---|---|---|
| POST `/account/deletion-code` | customer | mails a fresh code (key `delete:<email>`, never in subject) |
| DELETE `/account/request-deletion` | customer | body `{code}` or `{id_token}` (Google, must match the account); sets `deletion_requested_at`, `deletion_scheduled_at = now + account_deletion_grace_days` (default 14), revokes sessions; repeat keeps the first date; staff/admin get 403 |
| POST `/account/cancel-deletion` | customer | 409 when nothing is pending; signing in (OTP or Google) cancels too and notifies in-app and by email |
| POST `/account/deletion-request` {email} then `/account/deletion-request/confirm` {email, code} | public | throttled 5/h and 10/10min; step 1 answers 200 with the same body for known, unknown and staff emails; wrong code and unknown email fail identically (422 `fields.code`) |
| GET `/account/export` | customer | own profile, orders summary, addresses (from orders), wishlist, alerts, notification prefs; throttled 5/h; no hashes/tokens/push keys |
| DELETE `/me` | customer | legacy: same purge routine, immediate |

`GET /me` gains `deletion_scheduled_at` (null normally). `php spark accounts:purge [--limit=25]` and cron task `accounts:purge` purge accounts past the grace period (locked, chunked, idempotent), then reduce anonymised orders older than `order_retention_days` (default 1825, owner-confirmed; migration `2026-12-11-000001` seeds 14 and 1825) to totals. Orders stay as anonymised records; the user row stays as a PII-free tombstone while orders reference it. Migration `2026-12-03-000001` (users.deletion_requested_at/deletion_scheduled_at/purged_at, orders.anonymized_at/totals_only_at). Settings (admin PATCH /admin/settings): `account_deletion_grace_days` 1-90, `order_retention_days` 30-3650.


Unset `policy_return`, `delivery_notes`, `policy_pickup`, `policy_inspection`, `policy_inspection_title` (GET /shop, admin settings) are returned as empty strings; the API no longer invents policy text. Migration `BlankSeededPolicyTexts` blanks rows still holding the old defaults.
