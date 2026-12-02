# Store pages: format, tokens, protected pages, production steps

Every public page of the shop (privacy, terms, returns, delivery, contact, faq, delete-account, about) is stored in the
`pages` table and edited in the admin. There is no built-in policy text in the website or the app: what the admin saves
is what customers, Google Play reviewers and crawlers see.

## Text format (plain text only)

- A blank line starts a new paragraph. A line break inside a paragraph is kept.
- `## Title` is a heading, `### Title` a sub-heading (FAQ questions use it).
- Lines starting with `- ` are list items (consecutive lines form one list).
- Links: write `https://example.com`, `mailto:name@example.com` or `tel:+249912345678` as plain text (a bare email
  address is linked too). `http://`, `javascript:`, `data:` and other schemes are rejected.
- HTML is not supported: tags are stripped when the page is saved.
- Limits: title up to 120 characters, body up to 60000 characters. Optional English text in `title_en` / `body_en`
  (served with `?lang=en`; Arabic is served when there is no English text). `effective_date` is `YYYY-MM-DD` or empty.

## Tokens

`{{token}}` is replaced when the page is served. An unknown token is rejected on save (422, the message lists the
unknown ones).

- Owner values (admin settings, `policy_values`, public read-only `GET /api/v1/policies/values`):
  `legal_entity`, `contact_email`, `effective_date`, `grace_days`, `retention_days`, `hosting_country`, `return_window`,
  `refund_method`, `delivery_time`, `failed_delivery`, `governing_law`, `liability`, `suspension_terms`.
  `grace_days` / `retention_days` are always equal to the settings `account_deletion_grace_days` / `order_retention_days`.
  `effective_date` is shown as "30 نوفمبر 2026". An unset value shows as a dash.
- Shop facts (store settings): `shop_address`, `shop_phone`, `shop_whatsapp`, `working_hours`, `brand` (shop name),
  `lock_duration` / `lock_hours` (price lock time, "4 ساعات").
- Block token `{{delete_account_form}}`: put it on a line of its own. The website and the app replace it with the real
  account-deletion form; the static HTML shows a link to the form page (`/delete-account/request`).

## What is checked on every save

Banned marketing phrases (same list as promotions), the reference-currency / exchange-rate words, unknown tokens,
forbidden links, and any sentence that contradicts the owner return policy (no returns after receipt; a full refund only for a
clear technical defect the device page did not state): a return period in days, "within N days" next to return / refund /
exchange, fees on a return, returns accepted after receipt. Negated sentences ("لا إرجاع بعد الاستلام") pass.
Rules: `app/Libraries/ReturnsPolicyGuard.php` (port of `wex-web/tools/lint_returns.py`).

## Protected pages: privacy, terms, delete-account

Google Play requires these three. They cannot be deleted, deactivated or saved empty, need at least 300 characters,
`delete-account` must keep `{{delete_account_form}}` and `privacy` must keep `{{contact_email}}`. The save is refused with a
clear Arabic message (422, field errors).

## Revisions

Every change of the text keeps the previous version in `page_revisions` (the last 10 per page).
`GET /api/v1/admin/pages/{id}/revisions` lists them; `POST /api/v1/admin/pages/{id}/restore/{revisionId}` brings one back
(the replaced version is kept too, so a restore can be undone). Creating, editing, deleting, toggling, restoring and listing revisions are admin-only (staff get 403); staff may only read the list and a single page. The audit log records who
changed which page, with lengths and a digest, never the text itself.

## Owner responsibility

Edited pages are the owner's legal responsibility. The software checks form and the return policy, not legal correctness.
Play-required pages (privacy, terms, delete-account) must stay active and complete: the privacy policy must state what the
app collects, the deletion page must explain how to delete the account and what happens to the data, and the contact email
must work. Re-read them before every Play submission.

## One page per slug

`pages.slug` has a UNIQUE index (MySQL and SQLite), so two pages (hence two ACTIVE pages) with the same slug cannot exist.
The admin create/update paths answer 422 with an Arabic message ("معرف الرابط مستخدم بالفعل.") and `PageModel` carries the
same `is_unique` rule. `/privacy` and `GET /api/v1/pages/privacy` serve only the page with slug `privacy`, never the legacy
`privacy-policy` row.

## Production steps

1. BACK UP THE PRODUCTION DATABASE first (full dump, keep it until step 5 is done). The migration below changes page data.
2. Extract the upgrade zip over the web root.
3. `curl -X POST -H "X-Cron-Token: <CRON_TOKEN>" https://<domain>/api/v1/internal/upgrade`: runs the migrations AND seeds
   the 8 pages (idempotent: a missing page is created, a page an admin edited is never touched, an untouched legacy default
   is replaced once), then runs the two data steps below once more (the pages exist only after seeding). With SSH:
   `php spark migrate` then `php spark pages:seed-policies`. A fresh install seeds them through the production seeder.
4. Open `/privacy`, `/terms`, `/returns`, `/delivery`, `/contact`, `/faq`, `/delete-account`, `/about` and each with
   `?lang=en`: each answers 200 with the page text in the raw HTML (view source / `curl`). Read `writable/` for the reports.
5. Re-check the Play Console URLs (privacy policy, delete-account) answer 200. In the admin: fill the owner values (hosting
   country, delivery time, failed delivery, effective date) in the settings, then re-read each page.

### What migration 2026-12-14-000001 (MigrateFaqAndDeactivateLegacyPages) changes

Data only, idempotent, deletes nothing (the old `faq_items` table and its endpoints stay until Round C.5).

- FAQ: if the stored `faq` page is still the seeded default (seeded_hash = hash of the current seed, edited_at empty, text equal
  to the seed), the ACTIVE old entries (by sort_order, then id) are appended under `## أسئلة المتجر` as `### question`, answer
  line, blank line. Each entry must pass the same validation as an admin save (banned phrases, returns guard, tokens, links);
  failing entries are skipped. The previous text is kept as a revision (restorable in the admin). `seeded_hash` is kept and
  `edited_at` stays empty (this is not an admin edit; the seeder never rewrites a page that has a seeded_hash). A marker
  heading makes a second run a no-op. If an admin edited the page, it is left untouched; the entries (id + first 40
  characters of the question) are logged (`log_message`) and written to `writable/pages-faq-migration.json` so the owner can
  add them by hand. Skipped entries are in the same file.
- Legacy pages: the old `privacy-policy` row is DEACTIVATED (never deleted) when a `privacy` page exists; logged and written to
  `writable/pages-legacy-deactivated.json`. Admin-made pages with other slugs are not touched. The run aborts loudly, listing
  the slugs, if two rows ever share a slug.
- `down()` does nothing: restore the FAQ page from its revision in the admin and re-activate a page by hand if needed.

Content source of the seed: `app/Libraries/data/policy_pages.json`, generated by `php tools/build_policy_pages.php` from
`../wex-web/src/content/policies/*.json` (commit the result; production never reads the web repo).
