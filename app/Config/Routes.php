<?php

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */

// Browser installer for hosts without SSH (404 unless INSTALL_TOKEN is set; see InstallController)
$routes->match(['GET', 'POST'], 'api/install', '\App\Controllers\InstallController::index', ['filter' => 'throttle:20,600,install_ui']);

// API Version 1 Routes
$routes->group('api/v1', ['namespace' => 'App\Controllers\Api\V1'], static function (RouteCollection $routes) {
    // Health check
    $routes->get('ping', 'PingController::index');
    $routes->get('health', 'HealthController::live', ['filter' => 'throttle:120,60,health_live']);
    $routes->get('health/status', 'HealthController::index', ['filter' => 'throttle:60,60,health']);
    $routes->get('app-config', 'AppConfigController::index', ['filter' => 'throttle:120,60,app_config']);

    // Shared-hosting internals (404 unless CRON_TOKEN / INSTALL_TOKEN are configured)
    $routes->match(['get', 'post'], 'internal/cron', 'InternalController::cron', ['filter' => 'throttle:12,60,cron']);
    $routes->post('internal/install', 'InternalController::install', ['filter' => 'throttle:5,600,install']);
    $routes->post('internal/upgrade', 'InternalController::upgrade', ['filter' => 'throttle:5,600,upgrade']);

    // Authentication (Public)
    $routes->group('auth', static function (RouteCollection $routes) {
        $routes->post('google', 'AuthController::google', ['filter' => 'throttle:30,60,google_auth']);
        $routes->post('email/request', 'AuthController::requestEmailOtp', ['filter' => 'throttle:10,3600,otp_req']);
        $routes->post('email/verify', 'AuthController::verifyEmailOtp', ['filter' => 'throttle:10,600,otp_ver']);
        // Test-only: not even registered in production (the controller also refuses).
        if (ENVIRONMENT !== 'production') {
            $routes->post('testing-login', 'AuthController::testingLogin');
        }
        $routes->post('refresh', 'AuthController::refresh', ['filter' => 'throttle:60,60,token_refresh']);
        $routes->post('logout', 'AuthController::logout');
        $routes->post('logout-all', 'AuthController::logoutAll', ['filter' => 'auth']);
    });

    // Current User Profile & Preferences (Authenticated)
    $routes->group('me', ['filter' => 'auth'], static function (RouteCollection $routes) {
        $routes->get('/', 'MeController::show');
        $routes->patch('/', 'MeController::update');
        $routes->patch('preferences', 'MeController::updatePreferences');
        $routes->post('link-google', 'MeController::linkGoogle');
        $routes->post('unlink-google', 'MeController::unlinkGoogle');
        // Legacy path now delegates to the re-auth + grace-period flow (SEC-02); body needs {code} or {id_token}.
        $routes->delete('/', 'AccountController::requestDeletion', ['filter' => 'throttle:10,600,acct_del']);
    });

    // Account deletion and data rights. Public pair = web /delete-account for users who cannot open the app.
    $routes->group('account', static function (RouteCollection $routes) {
        $routes->post('deletion-request', 'AccountController::publicRequest', ['filter' => 'throttle:5,3600,acct_del_req']);
        $routes->post('deletion-request/confirm', 'AccountController::publicConfirm', ['filter' => 'throttle:10,600,acct_del_confirm']);
        $routes->group('', ['filter' => 'auth'], static function (RouteCollection $routes) {
            $routes->post('deletion-code', 'AccountController::deletionCode', ['filter' => 'throttle:5,3600,acct_del_code']);
            $routes->delete('request-deletion', 'AccountController::requestDeletion', ['filter' => 'throttle:10,600,acct_del']);
            $routes->post('cancel-deletion', 'AccountController::cancelDeletion', ['filter' => 'throttle:10,600,acct_cancel']);
            $routes->get('export', 'AccountController::export', ['filter' => 'throttle:5,3600,acct_export']);
        });
    });

    // Customer Orders & Payment Proofs (Authenticated)
    $routes->group('orders', ['filter' => 'auth'], static function (RouteCollection $routes) {
        $routes->get('/', 'OrderController::index');
        $routes->post('/', 'OrderController::create', ['filter' => 'throttle:10,60,order_create']);
        $routes->get('(:segment)', 'OrderController::show/$1');
        $routes->post('(:segment)/cancel', 'OrderController::cancel/$1', ['filter' => 'throttle:10,60,order_cancel']);
        $routes->post('(:segment)/reorder', 'OrderController::reorder/$1', ['filter' => 'throttle:10,60,order_reorder']);
        $routes->post('(:segment)/payment-proof', 'PaymentProofController::upload/$1', ['filter' => 'throttle:10,300,proof_upload']);
        $routes->get('(:segment)/payment-proof/(:num)/image', 'PaymentProofController::streamImage/$1/$2');
    });

    // Wishlist (Authenticated)
    $routes->group('wishlist', ['filter' => ['auth', 'throttle:120,60,wishlist']], static function (RouteCollection $routes) {
        $routes->get('/', 'WishlistController::index');
        $routes->post('/', 'WishlistController::add');
        $routes->delete('(:num)', 'WishlistController::remove/$1');
    });

    // Product alerts (Authenticated)
    $routes->group('alerts', ['filter' => ['auth', 'throttle:60,60,alerts']], static function (RouteCollection $routes) {
        $routes->get('/', 'AlertController::index');
        $routes->post('/', 'AlertController::create');
        $routes->delete('(:num)', 'AlertController::delete/$1');
    });

    // Coupons (Authenticated, rate limited: stops code guessing)
    $routes->post('coupons/validate', 'CouponController::check', ['filter' => ['auth', 'throttle:20,60,coupon_validate']]);

    // In-App Notifications (Authenticated)
    $routes->group('notifications', ['filter' => 'auth'], static function (RouteCollection $routes) {
        $routes->get('/', 'NotificationController::index');
        $routes->get('unread-count', 'NotificationController::unreadCount');
        $routes->patch('(:num)/read', 'NotificationController::markRead/$1');
        $routes->post('mark-all-read', 'NotificationController::markAllRead');
        $routes->post('read-all', 'NotificationController::markAllRead');
        $routes->get('prefs', 'NotificationController::prefs');
        $routes->put('prefs', 'NotificationController::updatePrefs');
        $routes->post('(:num)/read', 'NotificationController::markRead/$1');
        $routes->delete('(:num)', 'NotificationController::delete/$1');
    });

    // Push Notifications (Authenticated + Rate Limited)
    $routes->group('push', ['filter' => ['auth', 'throttle:60,60,push']], static function (RouteCollection $routes) {
        $routes->get('config', 'PushController::config');
        $routes->get('subscriptions', 'PushController::listSubscriptions');
        $routes->post('subscriptions', 'PushController::subscribe');
        $routes->delete('subscriptions', 'PushController::unsubscribe');
        $routes->delete('subscriptions/(:num)', 'PushController::deleteSubscription/$1');
        $routes->get('preferences', 'PushController::getPreferences');
        $routes->put('preferences', 'PushController::updatePreferences');
        $routes->post('test', 'PushController::sendTest', ['filter' => ['auth', 'throttle:10,60,push_test']]);
    });

    // Public Catalog
    $routes->get('shop', 'SettingsController::shop');
    $routes->get('categories', 'CategoryController::index');
    $routes->get('brands', 'BrandController::index');
    $routes->get('spec-schema', 'SpecSchemaController::index', ['filter' => 'throttle:120,60,spec_schema']);
    $routes->post('cart/quote', 'CartController::quote', ['filter' => 'throttle:60,60,cart_quote']);
    $routes->get('promotions', 'PromotionController::index');
    $routes->post('promotions/(:num)/events', 'PromotionController::event/$1', ['filter' => 'throttle:60,60,promo_event']);
    $routes->get('products', 'ProductController::index');
    $routes->get('products/facets', 'ProductController::facets', ['filter' => 'throttle:120,60,catalog_facets']);
    $routes->get('products/compare', 'ProductController::compare', ['filter' => 'throttle:120,60,catalog_compare']);
    $routes->get('products/(:segment)/related', 'ProductController::related/$1');
    $routes->get('products/(:segment)/user-state', 'ProductController::userState/$1', ['filter' => 'throttle:120,60,product_user_state']);
    $routes->get('search/suggestions', 'SearchController::suggestions', ['filter' => 'throttle:60,60,search_suggest']);
    $routes->get('products/(:segment)', 'ProductController::show/$1');
    $routes->get('shipping-zones', 'ShippingZoneController::index');

    // Public Announcements
    $routes->get('announcements', 'AnnouncementController::index');

    // Public Recent Purchases (Storefront Ticker)
    $routes->get('recent-purchases', 'RecentPurchasesController::index');

    // Public Content (Direct + Content prefix aliases)
    $routes->get('hero-slides', 'ContentController::heroSlides');
    $routes->get('home-sections', 'ContentController::homeSections');
    $routes->get('faq', 'ContentController::faq');
    $routes->get('pages', 'ContentController::pages');
    $routes->get('pages/overrides', 'ContentController::pageOverrides');
    $routes->get('pages/(:segment)/html', 'PageHtmlController::show/$1');
    $routes->get('pages/(:segment)', 'ContentController::page/$1');
    $routes->get('policies/values', 'PolicyController::values');

    $routes->group('content', static function (RouteCollection $routes) {
        $routes->get('hero-slides', 'ContentController::heroSlides');
        $routes->get('home-sections', 'ContentController::homeSections');
        $routes->get('faq', 'ContentController::faq');
        $routes->get('pages', 'ContentController::pages');
        $routes->get('pages/overrides', 'ContentController::pageOverrides');
        $routes->get('pages/(:segment)', 'ContentController::page/$1');
    });

    // Admin & Staff Operations (Auth + Role Filter)
    $routes->group('admin', ['filter' => ['auth', 'role:admin,staff']], static function (RouteCollection $routes) {
        // Operational Dashboard (Admin & Staff)
        $routes->get('dashboard', 'Admin\DashboardController::index');
        $routes->get('activity', 'Admin\ActivityController::feed');
        $routes->post('exports/log', 'Admin\ExportAdminController::log', ['filter' => 'throttle:10,60,export_log']);
        $routes->get('alerts', 'Admin\AlertAdminController::index');
        $routes->get('customers', 'Admin\CustomerAdminController::index');

        // Orders & Payment Reviews (Staff & Admin)
        $routes->get('orders', 'Admin\OrderAdminController::index');
        $routes->get('orders/(:segment)', 'Admin\OrderAdminController::show/$1');
        $routes->patch('orders/(:segment)/status', 'Admin\OrderAdminController::updateStatus/$1');
        $routes->post('orders/(:segment)/notes', 'Admin\OrderAdminController::addNote/$1', ['filter' => 'throttle:30,60,order_note']);
        $routes->post('orders/(:segment)/lock', 'Admin\OrderAdminController::extendLock/$1');
        $routes->post('orders/(:segment)/extend-lock', 'Admin\OrderAdminController::extendLockStrict/$1', ['filter' => 'throttle:30,60,order_extend_lock']);
        $routes->post('orders/(:segment)/reset-orphan', 'Admin\OrderAdminController::resetOrphan/$1');
        $routes->post('orders/(:segment)/proofs/(:num)/review', 'Admin\PaymentAdminController::review/$1/$2');

        // Payment Accounts CRUD (Admin only)
        $routes->get('payment-accounts', 'Admin\PaymentAccountAdminController::index', ['filter' => 'role:admin']);
        $routes->post('payment-accounts', 'Admin\PaymentAccountAdminController::create', ['filter' => 'role:admin']);
        $routes->get('payment-accounts/(:num)', 'Admin\PaymentAccountAdminController::show/$1', ['filter' => 'role:admin']);
        $routes->patch('payment-accounts/(:num)', 'Admin\PaymentAccountAdminController::update/$1', ['filter' => 'role:admin']);
        $routes->delete('payment-accounts/(:num)', 'Admin\PaymentAccountAdminController::delete/$1', ['filter' => 'role:admin']);
        $routes->patch('payment-accounts/(:num)/toggle', 'Admin\PaymentAccountAdminController::toggle/$1', ['filter' => 'role:admin']);
        $routes->post('payment-accounts/reorder', 'Admin\PaymentAccountAdminController::reorder', ['filter' => 'role:admin']);

        // Announcements Management (Admin & Staff)
        $routes->get('announcements', 'Admin\AnnouncementAdminController::index');
        $routes->post('announcements', 'Admin\AnnouncementAdminController::create');
        $routes->get('announcements/(:num)', 'Admin\AnnouncementAdminController::show/$1');
        $routes->patch('announcements/(:num)', 'Admin\AnnouncementAdminController::update/$1');
        $routes->delete('announcements/(:num)', 'Admin\AnnouncementAdminController::delete/$1');
        $routes->patch('announcements/(:num)/toggle', 'Admin\AnnouncementAdminController::toggle/$1');

        // Recent Purchases Ticker Management (Admin & Staff)
        $routes->get('recent-purchases', 'Admin\RecentPurchasesAdminController::index');
        $routes->patch('recent-purchases/(:num)/toggle-hide', 'Admin\RecentPurchasesAdminController::toggleHide/$1');
        $routes->patch('recent-purchases/settings', 'Admin\RecentPurchasesAdminController::settings');

        // Content Management - Hero Slides (Admin & Staff)
        $routes->get('hero-slides', 'Admin\HeroSlideAdminController::index');
        $routes->post('hero-slides', 'Admin\HeroSlideAdminController::create');
        $routes->get('hero-slides/(:num)', 'Admin\HeroSlideAdminController::show/$1');
        $routes->patch('hero-slides/(:num)', 'Admin\HeroSlideAdminController::update/$1');
        $routes->delete('hero-slides/(:num)', 'Admin\HeroSlideAdminController::delete/$1');
        $routes->patch('hero-slides/(:num)/toggle', 'Admin\HeroSlideAdminController::toggle/$1');
        $routes->post('hero-slides/reorder', 'Admin\HeroSlideAdminController::reorder');

        // Content Management - Home Sections (Admin & Staff)
        $routes->get('home-sections', 'Admin\HomeSectionAdminController::index');
        $routes->post('home-sections', 'Admin\HomeSectionAdminController::create');
        $routes->get('home-sections/(:num)', 'Admin\HomeSectionAdminController::show/$1');
        $routes->patch('home-sections/(:num)', 'Admin\HomeSectionAdminController::update/$1');
        $routes->delete('home-sections/(:num)', 'Admin\HomeSectionAdminController::delete/$1');
        $routes->patch('home-sections/(:num)/toggle', 'Admin\HomeSectionAdminController::toggle/$1');
        $routes->post('home-sections/reorder', 'Admin\HomeSectionAdminController::reorder');

        // Content Management - FAQ Items (Admin & Staff)
        $routes->get('faq', 'Admin\FaqAdminController::index');
        $routes->post('faq', 'Admin\FaqAdminController::create');
        $routes->get('faq/(:num)', 'Admin\FaqAdminController::show/$1');
        $routes->patch('faq/(:num)', 'Admin\FaqAdminController::update/$1');
        $routes->delete('faq/(:num)', 'Admin\FaqAdminController::delete/$1');
        $routes->patch('faq/(:num)/toggle', 'Admin\FaqAdminController::toggle/$1');
        $routes->post('faq/reorder', 'Admin\FaqAdminController::reorder');

        // Content Management - Pages (staff read only; every write, restore and revisions are admin only)
        $routes->get('pages', 'Admin\PageAdminController::index');
        $routes->post('pages', 'Admin\PageAdminController::create', ['filter' => 'role:admin']);
        $routes->get('pages/(:num)', 'Admin\PageAdminController::show/$1');
        $routes->patch('pages/(:num)', 'Admin\PageAdminController::update/$1', ['filter' => 'role:admin']);
        $routes->get('pages/(:num)/revisions', 'Admin\PageAdminController::revisions/$1', ['filter' => 'role:admin']);
        $routes->post('pages/(:num)/restore/(:num)', 'Admin\PageAdminController::restore/$1/$2', ['filter' => 'role:admin']);
        $routes->delete('pages/(:num)', 'Admin\PageAdminController::delete/$1', ['filter' => 'role:admin']);
        $routes->patch('pages/(:num)/toggle', 'Admin\PageAdminController::toggle/$1', ['filter' => 'role:admin']);

        // Coupons (Admin only)
        $routes->get('coupons', 'Admin\CouponAdminController::index', ['filter' => 'role:admin']);
        $routes->post('coupons', 'Admin\CouponAdminController::create', ['filter' => 'role:admin']);
        $routes->get('coupons/(:num)', 'Admin\CouponAdminController::show/$1', ['filter' => 'role:admin']);
        $routes->patch('coupons/(:num)', 'Admin\CouponAdminController::update/$1', ['filter' => 'role:admin']);
        $routes->delete('coupons/(:num)', 'Admin\CouponAdminController::delete/$1', ['filter' => 'role:admin']);

        // Promotions (Admin only)
        $routes->get('promotions', 'Admin\PromotionAdminController::index', ['filter' => 'role:admin']);
        $routes->post('promotions', 'Admin\PromotionAdminController::create', ['filter' => 'role:admin']);
        $routes->get('promotions/(:num)', 'Admin\PromotionAdminController::show/$1', ['filter' => 'role:admin']);
        $routes->patch('promotions/(:num)', 'Admin\PromotionAdminController::update/$1', ['filter' => 'role:admin']);
        $routes->delete('promotions/(:num)', 'Admin\PromotionAdminController::delete/$1', ['filter' => 'role:admin']);
        $routes->patch('promotions/(:num)/toggle', 'Admin\PromotionAdminController::toggle/$1', ['filter' => 'role:admin']);
        $routes->post('promotions/(:num)/duplicate', 'Admin\PromotionAdminController::duplicate/$1', ['filter' => 'role:admin']);
        $routes->post('promotions/(:num)/image', 'Admin\PromotionAdminController::image/$1', ['filter' => 'role:admin']);

        // Products CRUD (Admin only)
        // Spec engine v2 (reads: admin+staff via group; writes: admin only)
        $routes->get('spec-schema', 'Admin\SpecAdminController::schema');
        $routes->get('product-types', 'Admin\SpecAdminController::types');
        $routes->post('product-types', 'Admin\SpecAdminController::createType', ['filter' => 'role:admin']);
        $routes->post('product-types/reorder', 'Admin\SpecAdminController::reorderTypes', ['filter' => 'role:admin']);
        $routes->match(['put', 'patch'], 'product-types/(:num)', 'Admin\SpecAdminController::updateType/$1', ['filter' => 'role:admin']);
        $routes->patch('product-types/(:num)/hide', 'Admin\SpecAdminController::hideType/$1', ['filter' => 'role:admin']);
        $routes->delete('product-types/(:num)', 'Admin\SpecAdminController::deleteType/$1', ['filter' => 'role:admin']);
        $routes->get('spec-fields', 'Admin\SpecAdminController::fields');
        $routes->post('spec-fields', 'Admin\SpecAdminController::createField', ['filter' => 'role:admin']);
        $routes->post('spec-fields/reorder', 'Admin\SpecAdminController::reorderFields', ['filter' => 'role:admin']);
        $routes->match(['put', 'patch'], 'spec-fields/(:num)', 'Admin\SpecAdminController::updateField/$1', ['filter' => 'role:admin']);
        $routes->patch('spec-fields/(:num)/hide', 'Admin\SpecAdminController::hideField/$1', ['filter' => 'role:admin']);
        $routes->delete('spec-fields/(:num)', 'Admin\SpecAdminController::deleteField/$1', ['filter' => 'role:admin']);
        $routes->get('spec-fields/(:num)/options', 'Admin\SpecAdminController::options/$1');
        $routes->post('spec-fields/(:num)/options', 'Admin\SpecAdminController::addOption/$1', ['filter' => ['role:admin', 'throttle:30,60,spec_option']]);
        $routes->post('spec-fields/(:num)/options/reorder', 'Admin\SpecAdminController::reorderOptions/$1', ['filter' => 'role:admin']);
        $routes->match(['put', 'patch'], 'spec-options/(:num)', 'Admin\SpecAdminController::updateOption/$1', ['filter' => 'role:admin']);
        $routes->patch('spec-options/(:num)/hide', 'Admin\SpecAdminController::hideOption/$1', ['filter' => 'role:admin']);
        $routes->delete('spec-options/(:num)', 'Admin\SpecAdminController::deleteOption/$1', ['filter' => 'role:admin']);

        $routes->get('products', 'Admin\ProductAdminController::index', ['filter' => 'role:admin']);
        $routes->post('products/(:num)/restore', 'Admin\ProductAdminController::restore/$1', ['filter' => 'role:admin']);
        $routes->get('products/counts', 'Admin\ProductAdminController::counts', ['filter' => 'role:admin']);
        $routes->post('products', 'Admin\ProductAdminController::create', ['filter' => 'role:admin']);
        $routes->get('products/(:num)', 'Admin\ProductAdminController::show/$1', ['filter' => 'role:admin']);
        $routes->patch('products/(:num)', 'Admin\ProductAdminController::update/$1', ['filter' => 'role:admin']);
        $routes->delete('products/(:num)', 'Admin\ProductAdminController::delete/$1', ['filter' => 'role:admin']);
        $routes->patch('products/(:num)/stock', 'Admin\ProductAdminController::updateStock/$1', ['filter' => 'role:admin']);
        $routes->post('products/(:num)/accessories', 'Admin\ProductAdminController::linkAccessory/$1', ['filter' => 'role:admin']);
        $routes->delete('products/(:num)/accessories/(:num)', 'Admin\ProductAdminController::unlinkAccessory/$1/$2', ['filter' => 'role:admin']);

        // Product Images (Admin only)
        $routes->post('products/(:num)/images', 'Admin\ProductImageAdminController::upload/$1', ['filter' => 'role:admin']);
        $routes->put('products/(:num)/images/order', 'Admin\ProductImageAdminController::reorder/$1', ['filter' => 'role:admin']);
        $routes->patch('products/(:num)/images/(:num)', 'Admin\ProductImageAdminController::update/$1/$2', ['filter' => 'role:admin']);
        $routes->delete('products/(:num)/images/(:num)', 'Admin\ProductImageAdminController::delete/$1/$2', ['filter' => 'role:admin']);

        // Categories CRUD (Admin only)
        $routes->get('categories', 'Admin\CategoryAdminController::index', ['filter' => 'role:admin']);
        $routes->post('categories', 'Admin\CategoryAdminController::create', ['filter' => 'role:admin']);
        $routes->get('categories/(:num)', 'Admin\CategoryAdminController::show/$1', ['filter' => 'role:admin']);
        $routes->patch('categories/(:num)', 'Admin\CategoryAdminController::update/$1', ['filter' => 'role:admin']);
        $routes->delete('categories/(:num)', 'Admin\CategoryAdminController::delete/$1', ['filter' => 'role:admin']);

        // Brands CRUD (Admin only)
        $routes->get('brands', 'Admin\BrandAdminController::index', ['filter' => 'role:admin']);
        $routes->post('brands', 'Admin\BrandAdminController::create', ['filter' => 'role:admin']);
        $routes->get('brands/(:num)', 'Admin\BrandAdminController::show/$1', ['filter' => 'role:admin']);
        $routes->patch('brands/(:num)', 'Admin\BrandAdminController::update/$1', ['filter' => 'role:admin']);
        $routes->delete('brands/(:num)', 'Admin\BrandAdminController::delete/$1', ['filter' => 'role:admin']);

        // Media library: staff may upload/browse/edit (hero slides and products need the picker); delete/restore are admin only
        $routes->get('media', 'Admin\MediaAdminController::index');
        $routes->post('media', 'Admin\MediaAdminController::upload');
        $routes->get('media/(:num)', 'Admin\MediaAdminController::show/$1');
        $routes->patch('media/(:num)', 'Admin\MediaAdminController::update/$1');
        $routes->get('media/(:num)/usage', 'Admin\MediaAdminController::usage/$1');
        $routes->delete('media/(:num)', 'Admin\MediaAdminController::delete/$1', ['filter' => 'role:admin']);
        $routes->post('media/(:num)/restore', 'Admin\MediaAdminController::restore/$1', ['filter' => 'role:admin']);

        // Settings & Operational Configuration (Admin only)
        $routes->get('settings', 'Admin\SettingAdminController::index', ['filter' => 'role:admin']);
        $routes->patch('settings', 'Admin\SettingAdminController::update', ['filter' => 'role:admin']);
        $routes->get('setup-status', 'Admin\SettingAdminController::setupStatus', ['filter' => 'role:admin']);
        $routes->get('hosting/status', 'Admin\HostingAdminController::status', ['filter' => 'role:admin']);
        $routes->get('email/status', 'Admin\EmailAdminController::status', ['filter' => 'role:admin']);
        $routes->post('email/test', 'Admin\EmailAdminController::test', ['filter' => 'role:admin']);

        // Push Notifications Admin (Admin only)
        $routes->post('push/broadcast', 'Admin\PushAdminController::broadcast', ['filter' => ['role:admin', 'throttle:20,60,push_broadcast']]);
        $routes->get('push/stats', 'Admin\PushAdminController::stats', ['filter' => 'role:admin']);
        $routes->get('push/log', 'Admin\PushAdminController::log', ['filter' => 'role:admin']);
        $routes->put('push/settings', 'Admin\PushAdminController::updateSettings', ['filter' => 'role:admin']);
        if (ENVIRONMENT !== 'production') { // fake push provider log: test-only
            $routes->get('push/fake-log', 'Admin\PushAdminController::fakeLog', ['filter' => 'role:admin']);
            $routes->delete('push/fake-log', 'Admin\PushAdminController::fakeLog', ['filter' => 'role:admin']);
        }

        // Exchange Rates (AED -> SDG) (Admin only)
        $routes->get('rates', 'Admin\RateAdminController::index', ['filter' => 'role:admin']);
        $routes->post('rates', 'Admin\RateAdminController::update', ['filter' => 'role:admin']);

        // Shipping Zones (Admin only)
        $routes->get('shipping-zones', 'Admin\ShippingZoneAdminController::index', ['filter' => 'role:admin']);
        $routes->post('shipping-zones', 'Admin\ShippingZoneAdminController::create', ['filter' => 'role:admin']);
        $routes->patch('shipping-zones/(:num)', 'Admin\ShippingZoneAdminController::update/$1', ['filter' => 'role:admin']);
        $routes->delete('shipping-zones/(:num)', 'Admin\ShippingZoneAdminController::delete/$1', ['filter' => 'role:admin']);

        // User Management (Admin only)
        $routes->get('users', 'Admin\UserAdminController::index', ['filter' => 'role:admin']);
        $routes->get('users/(:num)', 'Admin\UserAdminController::show/$1', ['filter' => 'role:admin']);
        $routes->patch('users/(:num)/role', 'Admin\UserAdminController::updateRole/$1', ['filter' => 'role:admin']);
        $routes->patch('users/(:num)/status', 'Admin\UserAdminController::updateStatus/$1', ['filter' => 'role:admin']);

        // Audit Logs (Admin only)
        $routes->get('audit-logs', 'Admin\AuditAdminController::index', ['filter' => 'role:admin']);
    });
});

// Public storefront pages rendered with server-side meta (crawlers / WhatsApp previews).
// The SPA takes over in the browser; see App\Services\SeoService.
$routes->get('/', 'SeoController::page');
$routes->get('catalog', 'SeoController::page/catalog');
// The store pages come from the admin-edited pages table as static HTML (no JavaScript needed).
$routes->get('privacy', 'Api\V1\PageHtmlController::show/privacy');
$routes->get('terms', 'Api\V1\PageHtmlController::show/terms');
$routes->get('returns', 'Api\V1\PageHtmlController::show/returns');
$routes->get('delivery', 'Api\V1\PageHtmlController::show/delivery');
$routes->get('contact', 'Api\V1\PageHtmlController::show/contact');
$routes->get('faq', 'Api\V1\PageHtmlController::show/faq');
$routes->get('delete-account', 'Api\V1\PageHtmlController::show/delete-account');
$routes->get('about', 'Api\V1\PageHtmlController::show/about');
$routes->get('products/(:segment)', 'SeoController::page/products/$1');
$routes->get('pages/(:segment)', 'SeoController::page/pages/$1');
$routes->get('sitemap.xml', 'SeoController::sitemap');
$routes->get('robots.txt', 'SeoController::robots');

// Fallback 404 Override for API JSON envelope
$routes->set404Override('App\Controllers\Api\V1\ErrorController::notFound');
