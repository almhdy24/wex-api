# Banner source (one list for app and website)

Banners live in `promotions`. Both clients read `GET /api/v1/promotions?placement=&platform=`.

- Placement = WHERE: `home_strip`, `home_hero`, `store_inline`, `cart_promo`. Client-neutral.
- Platform = WHO: `all` (default), `app`, `web`. The app sends `platform=app`, the website `platform=web`; `all` shows on both.
- Legacy placements `web_hero`, `web_strip`, `web_inline` are aliases of `home_hero`, `home_strip`, `store_inline` on read and write
  (`PromotionRules::normalizePlacement`); storage always uses the new name. Migration `2026-12-18-000001` renamed old rows and set
  their platform to `web`, so website-only banners stayed website-only.
- Visible = active AND inside the schedule (all dates compared in UTC) AND (layout `text` OR has an image) AND platform matches.
  One rule: `PromotionRules::hiddenReason()`; the public list and the admin `visibility` object use it.
- Admin items carry `visibility`: `{visible, reason, reason_ar, platforms, shown_in, label_ar}`. Reasons: `inactive`, `not_started`,
  `expired`, `no_image` (`wrong_platform` only exists when a platform is asked, i.e. the public list).
- Freshness: `Cache-Control: public, max-age=0, must-revalidate` plus an ETag from `promotions_version` and the body digest.
  `promotions_version` (settings key) bumps on every create, update, toggle, duplicate, delete and image change; it is in
  `meta.promotions_version` of the list and `data.promotions_version` of `GET /app-config`.

Query before: `WHERE is_active=1 AND placement = :placement` then PHP filter (schedule, platform). Image layouts without an image were shown.
Query after: `WHERE is_active=1 AND placement IN (:new, :legacy aliases)` then PHP `hiddenReason(...) === null` (schedule, image, platform); max 5.
