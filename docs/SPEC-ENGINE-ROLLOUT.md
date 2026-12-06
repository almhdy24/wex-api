# Spec engine rollout (HelioHost / cPanel)

**Problem:** `GET /admin/spec-schema` returns the old schema shape (`input`, no `type`) because the engine tables
(`product_types`, `spec_fields`, `spec_options`) are empty. The usual cause: the import migration
`2026-11-30-000003_ImportLegacySpecDefinitions` ran **before the categories existed**, skipped them silently, and never
runs again. Laptops and phones are covered by the admin's built-in fallback; accessories, storefront spec filters and
the filter index are not, until the engine is seeded.

**What the seed does:** inserts only rows that are missing (matched by category + type + key), in one transaction. It
never updates or deletes anything, never touches `products`, and a second run changes nothing. Saved product specs
(`products.spec_data`) use the same keys and values in both shapes, so no product data migration is needed; values
that are not in a list (for example RAM `24`) stay stored, shown and editable.

## Which commits must be deployed

Deploy the `wex-api` branch `fix/round-c` (CI "Deploy package", the **upgrade** zip keeps `.env`, uploads and data). The
parts that matter for this rollout:

| commit | why |
|---|---|
| `d482219` specs: canonicalize typed select values | editing a product with a saved value like `32GB` or `1TB` stays valid under engine validation |
| this rollout commit (`specs:audit`, `specs:seed`, `specs:rollback`, transactional seeder, `SpecEngineSeeding`) | the commands below |
| `48453af`, `226b1f5` (contracts) | tests only, harmless |

The web admin from `wex-web` `fix/round-c` (commit `556ddf9` or later) handles both shapes; deploy it as well.

## Steps (in this order)

Run every command from the folder that contains `spark` (`_wex_core/` in the HelioHost layout; cPanel Terminal or SSH).
Both option styles work: `--name value` and `--name=value`.

1. **Back up the database.** cPanel > phpMyAdmin > Export (Quick, SQL), or
   `mysqldump -u DBUSER -p DBNAME > ~/backups/wex_$(date +%F).sql`. Do not continue without a file you can see.
2. **Deploy** the upgrade zip, then `php spark migrate` (a no-op if nothing is pending).
3. **Audit (read-only):** `php spark specs:audit`
   Expected before the seed: tables `0 rows`, `laptop/phone/accessory -> LEGACY`, `specs:seed would add: 16 types, 97 fields, 259 options`.
   If it prints `categories the seed cannot find`, the category slugs differ from `laptops`, `phones`, `accessories`;
   use the `--map` option in step 4 (for example `--map laptops=laptop-pcs,phones=mobiles,accessories=acc`).
4. **Dry run:** `php spark specs:seed` (no flag writes nothing; `--dry-run` is the same). Read the `+ type` / `+ field` lines
   and the `TOTAL` line.
5. **Real run:** `php spark specs:seed --apply`
   It prints `Inserted 16 types, 97 fields, 259 options.` and a **rollback manifest** path
   (`writable/spec-seed-YYYYMMDD-HHMMSS.json`). Keep that file.
6. **Rebuild the filter and search index:** `php spark catalog:reindex` (needed once so the storefront spec filters and
   search see the engine; safe to repeat).
7. **Audit again:** `php spark specs:audit`
   Expected: every type `-> ENGINE`, `would add: 0 types, 0 fields, 0 options`, `VERDICT: engine shape for every type`.
   `saved values not in any option list (kept as is)` is information, not an error.
8. **Check in the admin** (phone): add a product for each category. RAM, storage and screen are chips, generation and
   colour are selects, **accessories show their type list and fields**, and no grey diagnostics line about the legacy shape
   appears. Open one old laptop and one old phone: values are still there; save without changes.
   Storefront: category page filters (RAM, storage, ...) and the compare screen show rows.

Running step 5 twice is safe: the second run prints `Nothing to insert ... (no-op)` and writes no manifest.

## HelioHost without a shell: the same steps with curl

HelioHost has no SSH, so the upgrade call also runs the rollout. Put the cron token in a variable first
(`T=$(cat ~/.wex-secrets/cron-token.txt)`); `-d` is required (HelioHost rejects an empty POST). With a `specs` field the
call runs ONLY that action (no migrations, no pages):

```
U=https://wex-technology.com/api/v1/internal/upgrade
H='Content-Type: application/json'
curl -s -X POST -H "$H" -H "X-Cron-Token: $T" -d '{"specs":"audit"}'    $U   # step 3: read-only report (data.lines)
curl -s -X POST -H "$H" -H "X-Cron-Token: $T" -d '{"specs":"dry-run"}'  $U   # step 4: nothing is written
curl -s -X POST -H "$H" -H "X-Cron-Token: $T" -d '{"specs":"apply"}'    $U   # step 5: additive, one transaction
curl -s -X POST -H "$H" -H "X-Cron-Token: $T" -d '{"specs":"reindex"}'  $U   # step 6: filter and search index
curl -s -X POST -H "$H" -H "X-Cron-Token: $T" -d '{"specs":"audit"}'    $U   # step 7
```

If the category slugs differ, add a map: `{"specs":"apply","map":{"laptops":"laptop-pcs"}}` (use the same body for the dry run).
`apply` answers `inserted` counts and the manifest file name (kept in `writable/`); a second `apply` answers zeros and
writes nothing. A wrong or missing token gives 403/404, an unknown value 422. Rollback by curl is not offered (it deletes
rows): restore the SQL backup from step 1, or ask for `specs:rollback` to be run where a shell exists.

## Rollback

Only needed if something looks wrong after step 5.

```
php spark specs:rollback --manifest /full/path/writable/spec-seed-YYYYMMDD-HHMMSS.json          # dry run
php spark specs:rollback --manifest /full/path/writable/spec-seed-YYYYMMDD-HHMMSS.json --apply  # removes exactly those rows
php spark catalog:reindex
```

It deletes only the ids in the manifest. A seeded field that gained options after the seed (added in the admin) or a type
that gained fields is **kept and listed** (`kept: ...`). Products are never touched. With the engine empty again the API
returns the legacy shape and the admin's built-in fallback covers laptops and phones.
Hard rollback: restore the SQL file from step 1.

## New seed options on an engine that is already seeded (round C.7)

`apply` never touches existing engine rows, so options added to SpecSeedData later (Windows 11/10 Home and Pro) reach an
already-seeded install through the `SpecOptionsTopUp` migration, which the plain upgrade call runs:
`curl -s -X POST -H "X-Cron-Token: $T" https://wex-technology.com/api/v1/internal/upgrade`. It only inserts the missing
option values of seed fields that exist (never updates or deletes, idempotent) and lists the new ids in
`writable/spec-options-topup-*.json`. With the engine empty it does nothing (the legacy schema has the same list).

## Not covered / limits

* Existing engine rows are never modified. If an engine field exists but has no options (an old half-finished import),
  `specs:audit` lists it under `choice fields WITHOUT options`; fix it in the admin (spec manager) or restore the
  database to the state before the import and seed again.
* The seed never creates categories. Slugs that do not exist are reported and skipped.
* Free-text-only products (`free_text_only` in the audit) have no structured specs in either shape; the existing
  `BackfillStructuredSpecs` migration handles them, this rollout does not.
