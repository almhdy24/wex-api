# Data cleanup report (Round C.1 F) - read-only

Nothing in this report deletes or changes data. Every SQL below is a `SELECT`: the owner runs it on the production
database (phpMyAdmin / `mysql`) and decides. Findings are from `rg` over wex-api, wex-web and wex-app at branch `fix/round-c`.

The three typos (`8th Gem`, `Core i5400 HP`, `256SSD`) are NOT present in any seed, migration, fixture or doc in the three
repositories: they were typed by hand into the live catalogue. The SQL below finds them in the live database.

## 1. Seed and test data that must not reach production

| What | Where (file:line) | Reaches production? | Action |
| --- | --- | --- | --- |
| Dev seed: demo users, products, orders in every status, payment proofs | `app/Database/Seeds/DevSeeder.php` (whole file; orders at :176 :218 :244 :294 :353 :413 :481) | No: refuses `production` (`DevSeeder.php:15`), excluded from the package (`scripts/package-deploy.sh:34`, `scripts/verify-package.sh:23`) | none; keep |
| Demo delivery address with the mall name | `app/Database/Seeds/DevSeeder.php:221` (`أم درمان - الشهداء، جوار مول الواحة`) | No (dev only) | none |
| Dev cleanup script that deletes `WEX-DBG-%` orders and `*@example.com` users | `scripts/cleanup-dev-data.sh:36-66` | Not shipped; run by hand | owner may run it only on a COPY after checking the SELECTs in section 3 |
| Test notifications: `POST /push/test` creates a `test` notification per tap | `app/Controllers/Api/V1/PushController.php` (`sendTest`), `app/Config/PushTemplates.php` (`'test'`) | Yes (any signed-in user can create them) | see SQL 3.1; the row is harmless but should be deleted |
| Duplicate notifications (same user, type, order) | produced by repeated tests / retried events; reminders dedupe on `data_json` (`app/Commands/PushReminders.php:62-72`), other events do not | Possible | see SQL 3.1 |
| Expired test orders (`status = 'expired'` or `WEX-DBG-%`) | created by the order tests and smoke runs; expiry is lazy (`OrderService::refreshExpiry`) | Possible | see SQL 3.2 |
| Hard-coded mall address in old seeds | `app/Database/Migrations/2026-11-20-000002_...:488` (page body, now tokenised), `2026-11-26-000005_TokeniseDefaultContentDurations.php:16`, `2026-11-26-000007_RemoveHardCodedLocation.php:17,29,31` (these REMOVE it), `app/Database/Seeds/SettingsSeeder.php:21` (`shop_address` is blank: good) | Only in databases created before 2026-11-26 that were never edited | see SQL 3.4 |
| Recorded fixtures with the mall address (web test data, not shipped to the API host) | `wex-web/scripts/ci/fixtures/recorded/shop.json:6,21`, `faq.json:42`, `admin-settings.json:21`, `admin-pages.json:60`; `wex-web/tests/fixtures/shop.json:6,18`, `faq.json:42` | No (CI only) | update together with the owner's answer in 2 |

## 2. Store address conflict

Two spellings of the shop location exist:

- `مول الواحة، الشهداء، أم درمان` (the mall named "Al Waha"): API seeds/migrations above and the web fixtures listed above;
  wex-web docs (`docs/GLOSSARY-AR.md:134`, `docs/UX-AUDIT.md:49` and others).
- `مول أمدرمان، الشهداء` (the mall named "Omdurman"): `wex-web/docs/COPY-GUIDE.md:21` and `wex-app/docs/COPY-GUIDE.md:21`
  (the copy-guide row `مول أمدرمان - الشهداء -> مول أمدرمان، الشهداء`).
- App test data uses neither mall: `أم درمان، الشهداء` (`wex-app/test/v2_golden_test.dart:26`, `forms_keyboard_test.dart:28`,
  `features/checkout_test.dart:422`).

The code takes the address ONLY from the `shop_address` setting (`SettingsSeeder.php:21` ships it empty), so production shows
whatever the owner typed in Admin > Settings. Owner decision needed: which name is correct. Then set `shop_address` once and
make the docs/fixtures agree. See SQL 3.4 to see what is stored today.

## 3. Read-only SQL (SELECT only)

### 3.1 Duplicate and test notifications
```sql
-- duplicates: same user, type and order more than once
SELECT user_id, type, order_id, COUNT(*) AS copies, MIN(id) AS first_id, MAX(id) AS last_id
FROM notifications
GROUP BY user_id, type, order_id
HAVING COUNT(*) > 1
ORDER BY copies DESC;

-- test notifications created by POST /push/test
SELECT id, user_id, created_at FROM notifications WHERE type = 'test' ORDER BY id;

-- admin-only types sitting in a non-admin account (also: php spark notifications:audit)
SELECT n.id, n.user_id, n.type FROM notifications n
LEFT JOIN users u ON u.id = n.user_id
WHERE n.type LIKE 'admin\_%' AND (u.id IS NULL OR u.role NOT IN ('admin','staff'));
```

### 3.2 Expired and test orders
```sql
SELECT o.id, o.order_number, o.status, o.created_at, u.email
FROM orders o JOIN users u ON u.id = o.user_id
WHERE o.status = 'expired'
   OR o.order_number LIKE 'WEX-DBG-%'
   OR u.email LIKE '%@example.com' OR u.email LIKE '%@test.com' OR u.email LIKE 'testuser@%'
ORDER BY o.id;
```

### 3.3 The three typos (products, spec values, search index)
```sql
-- '8th Gem'  (probably "8th Gen": NOT auto-fixed, the owner confirms)
SELECT id, name, spec_data FROM products WHERE name LIKE '%8th Gem%' OR spec_data LIKE '%8th Gem%' OR specs LIKE '%8th Gem%' OR description LIKE '%8th Gem%';
SELECT product_id, field_key, value FROM spec_index WHERE value LIKE '%Gem%';

-- 'Core i5400 HP'  (garbled model name: likely "HP ... Core i5-4xxx"; the real model is on the device)
SELECT id, name, slug FROM products WHERE name LIKE '%i5400%' OR spec_data LIKE '%i5400%' OR specs LIKE '%i5400%';
SELECT product_id, field_key, value FROM spec_index WHERE value LIKE '%i5400%';

-- '256SSD' without GB/TB (could be 256 GB or 256 TB: NOT auto-fixed; 256 GB is almost certainly meant)
SELECT id, name, spec_data FROM products WHERE spec_data LIKE '%256SSD%' OR specs LIKE '%256SSD%' OR name LIKE '%256SSD%';
SELECT product_id, field_key, value FROM spec_index WHERE value LIKE '%256SSD%';

-- every spec value written without a space before the unit, or with odd casing (candidates for the same cleanup)
SELECT product_id, field_key, value FROM spec_index
WHERE value REGEXP '^[0-9]+(gb|tb|mb|GB|TB|MB|Gb|Tb)' OR value REGEXP '[0-9](st|nd|rd|th) ?gen' OR value LIKE '%SSD' AND value NOT LIKE '% %';
```
After the owner corrects a product in Admin (edit and save), the normalizer in section 4 tidies the unit/generation format
and the search index is refreshed by the save.

### 3.4 Store address wherever it is stored
```sql
SELECT `key`, value FROM settings WHERE `key` IN ('shop_address','shop_map_link','shop_whatsapp','working_hours');
SELECT slug, SUBSTRING(body, 1, 120) AS body_start FROM pages WHERE body LIKE '%مول%';
SELECT id, SUBSTRING(answer, 1, 120) AS answer_start FROM faq_items WHERE answer LIKE '%مول%';
SELECT `key` FROM settings WHERE value LIKE '%مول الواحة%' OR value LIKE '%مول أمدرمان%';
```

### 3.5 Banner and trust text still on the old wording (Round C.1 D1/D2 migrations fix these; use to verify)
```sql
SELECT id, placement, title, subtitle, cta_label FROM promotions WHERE subtitle LIKE '%نثبّت لك السعر%' OR title LIKE 'نسخة:%';
SELECT id, title, subtitle, button_label FROM hero_slides WHERE subtitle LIKE '%أجهزة مستوردة بأسعار واضحة%';
SELECT value FROM settings WHERE `key` = 'trust_points';
```

## 4. Spec format normalizer (new saves only)

`app/Libraries/SpecTextFormat.php`, called from `SpecValidator::text()` (admin product save, hardware text fields only: groups
cpu, memory, screen, gpu; never private fields, never on read, never in the backfill migrations).

Fixes (unambiguous only): `8gb -> 8 GB`, `1tb -> 1 TB`, `512 Gb -> 512 GB`, `12th gen / 12thgen / 12 th GEN -> 12th Gen`,
repeated spaces collapse. Left exactly as typed: `256SSD`, `8th Gem`, `Core i5400 HP`, `5 Gbps`. Tests:
`tests/unit/SpecTextFormatTest.php`.

Old rows are NOT rewritten by this change. Rows that need a manual fix (open the product in Admin, correct, save):
every product returned by SQL 3.3, specifically `8th Gem`, `Core i5400 HP`, `256SSD`, plus any row from the last query of 3.3
(values saved before this change that still have `8gb`-style spacing: re-saving the product applies the normalizer).

## 5. What the owner must do

1. Run SQL 3.1 / 3.2 / 3.3 / 3.4 and send or review the rows; decide what to delete (nothing was deleted here).
2. Decide the store address (section 2) and set `shop_address` in Admin > Settings.
3. Fix the three typo products by hand in Admin (the correct model/generation/capacity must come from the device).
4. Run `php spark notifications:audit` on the server (counts and ids only) and review any leak it lists (section 3.1, last query).


## Store address (owner decision 2026-12-01)
The owner chose the mall name **مول أمدرمان** (not مول الواحة). Fixed: the dev seed address and the glossary entry. The live `shop_address` setting is the source of truth for every page: set it in Admin > Settings to the full address (mall, area, city). Older docs/mockups that mention مول الواحة are historical.
