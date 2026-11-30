# Upgrade guide: release-v1 (API 1.1 to 1.13 + web + admin)

For the live site on HelioHost (no SSH). Takes about 20 minutes. Do it when few customers are online.
Also read `docs/DEPLOY_HELIOHOST.md` section 7 (Upgrades) and section 8 (Rollback).

## 0. What changes for customers and staff
- New error format, request ids, safer login (rate limits, no account enumeration), account deletion (in the app and at /delete-account), wishlist, alerts, coupons, compare, facets, new admin product form, media library, email controls, hosting status.
- Sending mail: sign-in codes now go through the Resend HTTPS API (SMTP ports are blocked on HelioHost).
- Policy texts (return, delivery, pickup, inspection) are now EMPTY until you set them in Admin > Settings. The web policy pages come from the new content source.

## 1. Before you start (10 minutes, one time)
1. Resend: create an account, verify your sending domain (DNS records), create an API key.
2. Create the mailbox or alias `unsubscribe@<your domain>` (the email footer tells customers to write there).
3. Back up (Plesk > Databases > Export Dump) and download `_wex_core/.env`.
4. Keep the previous upgrade zip for rollback.

## 2. Edit `_wex_core/.env` (File Manager > Edit)
REMOVE these old lines if present: `MAIL_PROTOCOL`, `MAIL_SENDMAIL_PATH`, `email.SMTPHost`, `email.SMTPUser`, `email.SMTPPass`, `email.SMTPPort`, `email.SMTPCrypto`.

ADD or SET these (the API refuses to start in production without the first two):
```
CI_ENVIRONMENT = production
JWT_SECRET = <already there: do NOT change it, that would sign everyone out>
encryption.key = hex2bin:<64 hex characters>        # new: generated for you on your phone, see below
CORS_ALLOWED_ORIGINS = https://wex-technology.com   # exact site origin(s), comma separated, no trailing slash
MAIL_DRIVER = send
MAIL_TRANSPORT = resend_api
RESEND_API_KEY = <your Resend key>
MAIL_FROM = noreply@<your verified domain>
MAIL_FROM_NAME = "Wex Technology"
```
`MAIL_DRIVER = log` is refused in production. Keep `CRON_TOKEN` and `VAPID_*` as they are.

The new `encryption.key` line was generated on your phone in `~/.wex-secrets/prod-encryption-key.txt` (not printed anywhere else). Paste that single line into `.env`.

## 3. Upload the zip
1. Turn on maintenance mode (create `.maintenance` in the web root, see DEPLOY_HELIOHOST section 6).
2. Upload `wex-technology-upgrade-<version>.zip` to the web root and Extract (overwrite). It never touches `.env`, `writable/` or uploaded images.
3. Delete `.maintenance`.

## 4. Run the database upgrade (migrations)
```
curl -X POST -H "Content-Type: application/json" -H "X-Cron-Token: <CRON_TOKEN>" -d '{}' https://wex-technology.com/api/v1/internal/upgrade
```
Expect `"success": true`. The firewall rejects a POST with no body, so keep `-d '{}'`. If the live site runs the `stabilize` branch this runs 25 new migrations (spec engine, spec index, wishlist, alerts, coupons, account deletion, email usage, media library, indexes, blank policy texts). They are additive.

## 5. Check (5 minutes)
1. `https://wex-technology.com/api/v1/ping` and `/api/v1/health` answer 200.
2. `https://wex-technology.com/api/v1/app-config` returns JSON with `min_supported_version` and `policy_urls`.
3. Sign in to the admin with your email: the code mail must arrive (Resend). If it does not, see the cause in `_wex_core/writable/logs/` (look for "Mail send failed"; a 403 from Resend means the domain is not verified).
4. Admin > Settings > البريد الإلكتروني: usage meter loads; send the test mail to yourself.
5. Admin > Settings > حالة الاستضافة: disk and cron load.
6. Open the store, a product, search, add to the wishlist while signed in.
7. Cron: `_wex_core/writable/cron_state.json` shows a recent `last_run` within 10 minutes (it also runs search reindex, image backfill, account purge, retention).

## 6. After the upgrade
- Admin > Settings: set return, delivery and pickup texts if you want them shown; set `store_url` when the Play listing exists.
- Hosting limits (HelioHost Tommy, forum figures, confirm in your dashboard): email defaults are 40 per day and 8 per hour, with sign-in codes reserved; only payment approved, payment rejected, ready for pickup and the deletion notices are on by default.
- One time: open the admin Audit log; old entries are redacted when read. To scrub stored secrets in old audit rows the command `audit:redact` exists; it can run from the cron entry `_wex_core/spark audit:redact` if HelioHost cron allows it, otherwise it is optional.

## 7. Rollback
Turn on maintenance, extract the previous upgrade zip over the web root, restore the database dump only if the old code fails on the new schema (migrations are additive). Put back your old `.env`. Delete `.maintenance`.
