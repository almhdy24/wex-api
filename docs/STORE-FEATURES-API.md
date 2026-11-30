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
| GET `/health` | public | `{status:"ok"}` or 503 `{status:"degraded"}`; one DB round trip |
| GET/POST/PATCH/DELETE `/admin/coupons[/{id}]` | admin | code unique, normalised to upper case; delete refused (409) once redeemed: deactivate instead |

## Coupon money rules
`min_total` is compared with the cart subtotal (before discounts). The discount applies to the payable amount after the app discount and never takes it to zero:
`total = roundUp(subtotal - app_discount - coupon_discount + delivery_fee, step)`. Order fields: `discount_sdg` (app discount, unchanged), `coupon_code`, `coupon_discount_sdg`.
Redemption happens inside the order transaction: a conditional `UPDATE coupons SET used_count = used_count + 1 WHERE ... used_count < max_uses` takes the row write lock, then window, min total and per-user count are checked; a rollback gives the use back. Cancelled or expired orders release the use once (`coupon_redemptions.released_at`).

## Alerts
Dispatch runs (a) after admin product update/stock change and (b) in the cron task `alerts:sweep` (covers stock returned by cancellations/expiry). Each alert is claimed with `UPDATE ... WHERE notified_at IS NULL`, so it notifies once even if both run together. Re-creating an alert re-arms it.

## Settings keys (PATCH /admin/settings, admin only)
`min_supported_version`, `latest_version` (x.y.z, min <= latest), `maintenance_enabled`, `maintenance_message_ar` (<=200), `store_hours` (JSON `{"1":{"open":"09:00","close":"21:00"},"5":null}`, ISO weekdays), `feature_flags` (JSON of booleans; known: wishlist, alerts, coupons, compare, reorder), `policy_url_privacy|terms|returns` (`/path` or https), plus existing `lock_hours` (price_lock_hours), `shop_whatsapp` (whatsapp_number).

## Reviewer account (store review sign-in)
Setting `reviewer_account` = `{enabled, email, code}` through PATCH /admin/settings. Off by default. The code (10-64 chars) is stored only as a password hash and is masked as `code_set` on read; omit `code` to keep it. When enabled, `POST /auth/email/verify` with that exact email and code skips the OTP check; no OTP mail is sent for that email. Rules: customer role only (staff/admin emails rejected at config time and at login), 5 failed codes per 15 minutes lock the email (429), every success and failure is written to the audit log (`reviewer_login`, `reviewer_login_failed`), never exposed in /app-config or /shop. A new reviewer user must send a `name` once like any new customer. Disable it after review. Orders placed by this account are real orders.

## Migrations (additive, down() provided, existence pre-checks)
`2026-12-02-000001` wishlist_items, `-000002` product_alerts, `-000003` coupons, coupon_redemptions and orders.coupon_id/coupon_code/coupon_discount_sdg.
