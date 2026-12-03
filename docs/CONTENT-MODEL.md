# Content model (Round C.5 audit)

What the admin can edit, where it is stored, what the API serves, and who reads it. Paths: web = `wex-web/src`,
admin = `wex-web/src/pages/admin`, app = `wex-app/lib`. "Ignored" means the admin can edit it but that client never
shows it. Contracts of the public shapes: `docs/contracts/*.json` (checked by `tests/feature/ContractSchemaTest.php`).

## 1. Concept map

| Concept | Table | API (public / admin) | Admin screen | Web component | App component | Verdict |
|---|---|---|---|---|---|---|
| Hero slides | `hero_slides` (DROPPED) | `/hero-slides`, `/admin/hero-slides*` (REMOVED) | `AdminHeroSlidesPage` (must be deleted) | none ever called `getHeroSlides` for display | `ContentRepository.heroSlides` never called | Dead on both clients. Removed, see section 4. |
| Banners / promotions | `promotions` (+ `views`, `clicks`) | `GET /promotions?placement&platform`, `POST /promotions/{id}/events`; `/admin/promotions*` | `AdminPromotionsPage`, `AdminPromotionFormPage` | `promo/PromoCarousel` (placements `home_hero`, `home_strip`, platform `web`; legacy `web_hero`/`web_strip` still accepted), `PromoBanner`, `PromoStrip` | `features/promotions/promo_carousel.dart` (`home_hero`), `home_screen.dart` strip (`home_strip`), `cart_promo_banner.dart` (`cart_promo`) | The one banner surface. Placements are client-neutral (`home_strip`, `home_hero`, `store_inline`, `cart_promo`); the client is chosen by `platform` (all|app|web). Legacy `web_*` names are aliases (see docs/BANNER-SOURCE.md). Check that a client renders `store_inline` before using it. |
| Announcement bar | `announcements` | `GET /announcements`; `/admin/announcements*` | `AdminAnnouncementsPage` | `store/AnnouncementBanner`, `AnnouncementToast`, `AnnouncementCard` (placements banner / toast / home) | none (the app shows `home_strip` promotions instead) | Web only. Kept, see section 4. |
| Home sections | `home_sections` | `GET /home-sections`; `/admin/home-sections*` | `AdminHomeSectionsPage` | `HomePage` renders them (title, source, source_value, limit, order, active) | model + repository exist but are never called: ignored | Admin edits are ignored by the app. See section 4. |
| Recent purchases | derived from `orders` (+ `orders.ticker_hidden`); setting `recent_purchases_enabled` | `GET /recent-purchases`; `/admin/recent-purchases*` | `AdminRecentPurchasesPage` | `store/RecentPurchasesToast` | none: ignored | Real orders only, anonymised, default OFF. |
| Coupons | `coupons`, `coupon_redemptions`, `orders.coupon_*` | `POST /cart/quote`, `POST /coupons/validate`, `POST /orders`; `/admin/coupons*` | `AdminCouponsPage` | `CheckoutPage` + `CheckoutSummary` coupon box (gated by flag `coupons`), `OrderDetailPage` | `checkout_screen.dart` (flag `coupons`), `order_detail_screen.dart` | Fully wired in both clients. |
| Trust points | setting `trust_points` (JSON, max 3) | `GET /app-config` -> `trust_points` | `AdminSettingsPage` (settings extra cards) | `common/TrustPoints.jsx`, footer, login page | `home/trust_strip.dart` | Single source is the API. Clients also hold fallback strings (`trust.returns` in `strings.g.*`); they must show nothing, not a copy, when the list is empty. |
| App banner notices | settings `maintenance_enabled`, `maintenance_message_ar`, `min_supported_version`, `latest_version`, `orders_enabled`, `orders_disabled_message` | `GET /app-config` (`maintenance`, versions), `GET /shop` (`orders_enabled`) | `AdminSettingsPage` | `common/AppBanner.jsx` (one banner: orders paused, announcements), `OrdersDisabledBanner` | `ui/app_banner.dart`, `app_gate/app_banner_slot.dart` | One component per client, fed by settings. Not a content table. |
| Notification broadcasts | `notifications`, `push_outbox`, `push_subscriptions` | `POST /admin/push/broadcast`; `GET /notifications*` | `components/admin/AdminPushSection` | `NotificationsPage`, service worker | `notifications_screen.dart`, `notification_router.dart` | Types live in `Config\PushTemplates` (single source, section 3). |
| Media library | `media_assets` + `media_id` on products images, promotions, announcements, brands, pages | `/admin/media*` | `AdminMediaPage`, `features/media/MediaPicker` | none (served URLs only) | none | One library; the hero slide reference is gone with the table. |
| FAQs | `faq_items` (legacy) and the stored page `faq` | `GET /faq`, `/content/faq`, `/admin/faq*` (legacy); `GET /pages/faq` (current) | `AdminPagesPage` (the page). No screen for `faq_items`. | `FaqPage` reads the stored page | `PolicyScreen(slug: 'faq')` reads the stored page | `faq_items` and its endpoints are dead: no client calls them. Kept only because `FaqPageConverter` migrated from it. Remove in a later round together with `FaqAdminController`. |
| Pages | `pages`, `page_revisions` | `GET /pages`, `/pages/overrides`, `/pages/{slug}`, `/pages/{slug}/html`; `/admin/pages*` | `AdminPagesPage` + `pagesEditor/` | `useStorePage`, `useStorePageList`, footer | `PolicyScreen` | Single source of policy text. |
| Store profile | settings `shop_*`, `working_hours`, `store_hours`, `footer_text`, `policy_*` | `GET /shop` (+ snapshot), `GET /app-config` (`store_address`, `store_hours`, `whatsapp_number`) | `AdminSettingsPage` | `normalizeShopInfo` | `shop.dart` | See the duplication table. |

## 2. Overlaps, dead code, ignored edits

- Hero slides vs banners: two tables for the same home carousel; neither client displayed slides. Removed.
- Announcement bar vs `web_strip` / `home_strip` promotions: both give a one-line bar. The web shows the announcement
  bar AND the promo strip; the app only the promo strip. They differ in capability (section 4), so both stay, but
  an owner should know that an announcement never reaches the app.
- `faq_items` + `/faq` + `/admin/faq*` + `ContentService` FAQ methods: dead since FAQs moved to the stored page.
- `SettingService::getPublicSettings()` was a second, drifting copy of `/shop` (no `store_hours`). Deleted (dead).
- Admin edits ignored by a client: announcements (app), home sections (app), recent purchases (app), banner
  placements `store_inline` / `web_inline` unless a client renders them. Home section `key` is ignored by both clients
  (React key fallback only). Home section source `accessories` is accepted by the API but the web query falls back to
  "newest" for it (`HomePage.homeSectionQuery` knows `newest`, `type`, `category`, `featured`).
- Reverse (client shows something the admin cannot edit): web `HomePage` built-in rows when no section is configured;
  fallback copies of trust text in `strings.g.*`.

## 3. Business rules held in more than one place

| Rule | Where it exists | Single source should be | Done in C.5 |
|---|---|---|---|
| Price rounding | `PriceService` (round, roundGrid, finalSdg); `PricingService` wraps it; `CouponService` uses `roundGrid`; web `formatters.js`, app `formatters.dart` only format | `PriceService` (API). Clients display `*_sdg` integers and never round. | Already single in the API. |
| Order status labels | `OrderStateMachine::getStatusLabel`; web `orderState.js`, `formatters.js`, `content/ar.js`, `eventTypes.js`, admin orders/payments pages; app strings | `OrderStateMachine` -> `status_label` in every order payload; `docs/contracts/order-statuses.json` pins the list and labels | Contract + test added. Clients must drop their own label tables for customer-facing text. |
| Order status transitions | `OrderStateMachine::canTransition` (API); web admin buttons | API (409 on a bad transition) | Unchanged. |
| Stock labels | `Product::getStockStatus` returns `in_stock/low_stock/out_of_stock`; web `productStatus.js` and app map to words | API status code; one label map per client | Unchanged (API already returns a code only). |
| Trust points | `TrustPointsService` (+ `DEFAULTS`); client fallback strings | `GET /app-config` `trust_points` | Contract added. |
| Store address / hours | `/shop` (`address`, `working_hours`, `store_hours`) and `/app-config` (`store_address`, `store_hours`) | `/shop` is the profile; `/app-config` mirrors two values for the app gate | Removed the third copy (`getPublicSettings`). |
| Return wording | `SettingService::DEFAULT_RETURN_POLICY` (+ `returnPolicy()`), settings `policy_return` / `returns_note` (two names for one text), stored page `returns`, `PolicyValuesService`, client strings `product.returnNote` | The stored `returns` page for the full text; `policy_return` (served through `returnPolicy()`) for the one-line note. `returns_note` is the retired alias. | `/shop` serves both names from one value (unchanged). Clients should read `policy_return`. |
| Notification types / filters | `Config\PushTemplates::CATEGORY_MAP`, `NotificationService::GROUPS` (was a hand-kept copy), app `notification_router.dart`, web `swPushHelpers.js` | `PushTemplates::CATEGORY_MAP` | Fixed: filters derive from it (`PushTemplates::centreGroups()`); `price_lock_extended` was missing from the "orders" filter. |
| Recent-purchase eligibility | was `completed` only; ticker flag `ticker_enabled` | `Wex::RECENT_PURCHASE_STATUSES`, `SettingService::recentPurchasesOn()` | Done. |

## 4. Round C.5 decisions

1. Hero slides: deleted (API side). The codebase has no placement `home_main`; the main home banner placement is
   `home_hero` (the app reads it), so converted slides go there. Migration `2026-12-16-000001_DropHeroSlidesConvertToBanners`:
   - a slide whose title AND (button label OR link) match an existing banner is NOT converted (logged `matched_existing`);
   - a slide that hits the banned-phrase list (including `تثبيت السعر والدفع عبر بنكك`, now in `app/Libraries/data/banned_phrases.txt`,
     `docs/copy/banned_phrases.txt` and `wex-web/docs/copy/banned_phrases.txt`) is NOT converted (`skipped_banned`);
   - every other slide becomes a banner: title, subtitle, button label (cta), link (`https://` -> `url`,
     `/catalog?type=x` -> `category`, `/products/slug` -> `product`, anything else -> no action and no button, logged),
     active flag (inserted inactive if the placement already has 5 active banners), order kept through `priority`
     (below the existing banners), `media_id`, image only when it is an API upload (`uploads/...`; a `/assets/...`
     path belongs to the web store and would be a broken image);
   - every slide is logged in table `hero_slide_conversions` (outcome + full JSON copy) and in
     `writable/hero-slides-migration.json`; then `DROP TABLE hero_slides`. Promotion stats are not touched.
   - `down()` recreates `hero_slides` with the original columns (+ `media_id` and its index), restores every logged
     slide with its id, deletes only the banners this migration inserted, drops the log table.
   - Leave `hero_slide_conversions` in place until the owner has checked the converted banners; drop it in a later migration.
   - Wording: slides never showed on web or app, so converted ACTIVE slides appear on the app home carousel for the
     first time. Review them in the admin Banners screen after the migration.
2. Announcements: kept, named «شريط الإعلان» in strings and docs. Merging into promotions as `top_bar` was rejected:
   an announcement has a long `body`, a severity `kind` (info/promo/warning), three placements (banner, toast, home
   card) and `is_dismissible`; promotions are short title + subtitle + call to action. Merging would drop those fields
   or bloat the promotion form.
3. Home sections: no change. They hold the definition of a product row (title, source, source_value, limit) besides
   order and visibility, and the web reads all of it; stripping would break the web. Findings are in section 2.
4. Recent purchases: there never was a free-text/fake table (the feed is derived from orders), so no rows to delete and
   no JSON report. Now: statuses `confirmed`, `ready_for_pickup`, `out_for_delivery`, `completed`; item =
   `label` ("عميل من {shipping area}" or "عميل"), `product_name`, `thumbnail`, `purchased_at`; one entry per order;
   setting `recent_purchases_enabled` (default OFF; `ticker_enabled` stays as a read/write alias in `/shop`, admin
   settings and the PATCH body); `toggle-hide` refuses an unconfirmed order. Migration `2026-12-16-000002`
   copies the old switch once.
5. Coupons: fully wired in the API (quote applies server-side, `redeem()` inside the order transaction under a row
   lock, `coupon_code`/`coupon_discount_sdg` stored on the order and returned in order details) and in both clients.
   The existing feature flag `coupons` (in `/app-config` `feature_flags`, default ON) is the switch; the client
   field is hidden with it. New: the server enforces it (quote ignores a code, validate and order creation reject it).
   The admin screen should hide when `feature_flags.coupons === false` (web admin task). Nothing is missing for the
   customer path.

## 5. Production run order and backup

Take a database backup BEFORE running migrations on production (`mysqldump` of the whole schema; the hero table is
dropped and cannot be recovered without it except through `down()` and the log table). Then `php spark migrate`.
Rollback: `php spark migrate:rollback` twice (setting, then hero slides). The rollback restores slides from the log
table, so do not drop `hero_slide_conversions` before you are sure.

## 6. Contracts

`docs/contracts/promotion.json`, `trust-point.json`, `shop.json`, `page.json`, `recent-purchase.json`,
`coupon-quote.json`, `order-statuses.json`. Public data objects are `additionalProperties: false`: add a field in the
API and the test fails until the schema is updated; the web and the app read the same files.
