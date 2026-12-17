<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Services\SettingService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;
use Tests\Support\Libraries\LeakScanner;

/**
 * Round C 5.1 LEAK TEST: no public (guest or customer) API response may contain the reference price, the
 * exchange rate or the reference currency, under any key name at any depth (Tests\Support\Libraries\LeakScanner).
 * Covers products list/detail/related/compare/facets, search suggestions, cart quote, orders (create/list/show),
 * shop, app-config and every other public read. The scanner itself is proven by LeakScannerTest; the injection
 * proof (a leaked key added to the presenter makes THIS test fail) is recorded in docs/LOGIC-AUDIT.md.
 *
 * @internal
 */
final class PublicPriceLeakTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $cust = '';

    protected function setUp(): void
    {
        parent::setUp();
        \Tests\Support\Concerns\OpenOrders::close();
        $s = new SettingService();
        $s->set('exchange_rate_sdg', '3012');
        $s->set('price_rounding_step', '5000');
        $s->set('orders_enabled', '1');
        $db = \Config\Database::connect();
        $db->table('products')->whereIn('id', [1, 2, 9])->update(['stock_quantity' => 20, 'is_active' => 1, 'is_draft' => 0, 'compare_at_price' => null]);
        $db->table('products')->where('id', 1)->update(['compare_at_price' => 1500]);
        $this->cust = $this->tokenFor($this->makeUser('leak_cust@example.com'));
    }

    /** @return list<array{string,string,?array}> */
    private function publicCalls(): array
    {
        $slug = (string) \Config\Database::connect()->table('products')->select('slug')->where('id', 1)->get()->getRow()->slug;

        return [
            ['GET', '/api/v1/products', null],
            ['GET', '/api/v1/products?per_page=50&sort=price_asc', null],
            ['GET', '/api/v1/products?sort=price_desc&limit=5', null],
            ['GET', '/api/v1/products?deal=1', null],
            ['GET', '/api/v1/products?min_price_sdg=1&max_price_sdg=999999999&type=laptop', null],
            ['GET', '/api/v1/products/' . $slug, null],
            ['GET', '/api/v1/products/' . $slug . '/related', null],
            ['GET', '/api/v1/products/compare?ids=1,2', null],
            ['GET', '/api/v1/products/facets', null],
            ['GET', '/api/v1/products/facets?type=laptop', null],
            ['GET', '/api/v1/search/suggestions?q=hp', null],
            ['GET', '/api/v1/search/suggestions?q=' . rawurlencode('لاب'), null],
            ['POST', '/api/v1/cart/quote', ['items' => [['product_id' => 1, 'quantity' => 2], ['product_id' => 9, 'quantity' => 1]]]],
            ['POST', '/api/v1/cart/quote', ['items' => [['product_id' => 1, 'quantity' => 1]], 'delivery_type' => 'delivery', 'shipping_zone_id' => 1, 'coupon_code' => 'NOPE']],
            ['GET', '/api/v1/shop', null],
            ['GET', '/api/v1/app-config', null],
            ['GET', '/api/v1/categories', null],
            ['GET', '/api/v1/brands', null],
            ['GET', '/api/v1/spec-schema', null],
            ['GET', '/api/v1/promotions', null],
            ['GET', '/api/v1/shipping-zones', null],
            ['GET', '/api/v1/announcements', null],
            ['GET', '/api/v1/recent-purchases', null],
            ['GET', '/api/v1/home-sections', null],
            ['GET', '/api/v1/faq', null],
            ['GET', '/api/v1/pages', null],
        ];
    }

    public function testNoPublicEndpointLeaksReferencePriceRateOrCurrency(): void
    {
        $scanned = 0;
        foreach ($this->publicCalls() as [$method, $path, $body]) {
            $r = $this->api($method, $path, null, $body);
            $this->assertContains($r->response()->getStatusCode(), [200, 422, 404], "$method $path -> unexpected status");
            $payload = $this->json($r);
            $hits = $path === '/api/v1/shop' ? LeakScanner::findInShop($payload) : LeakScanner::find($payload);
            $this->assertSame([], $hits, "$method $path leaks a reference price / rate key");
            $scanned++;
        }
        $this->assertGreaterThanOrEqual(25, $scanned);
    }

    public function testCustomerOrderResponsesDoNotLeak(): void
    {
        $o = $this->api('POST', '/api/v1/orders', $this->cust, [
            'order_type' => 'pickup', 'contact_phone' => '0912345678',
            'items' => [['product_id' => 1, 'quantity' => 1], ['product_id' => 9, 'quantity' => 2]],
        ]);
        $o->assertStatus(201);
        $created = $this->json($o);
        $this->assertSame([], LeakScanner::find($created), 'POST /orders leaks');
        $no = $created['data']['order_number'];

        foreach ([['GET', '/api/v1/orders', null], ['GET', "/api/v1/orders/$no", null], ['POST', "/api/v1/orders/$no/reorder", null],
                  ['GET', '/api/v1/wishlist', null], ['GET', '/api/v1/alerts', null], ['GET', '/api/v1/notifications', null], ['GET', '/api/v1/me', null],
                  ['POST', '/api/v1/coupons/validate', ['code' => 'NOPE', 'subtotal_sdg' => 100000]]] as [$method, $path, $body]) {
            $r = $this->api($method, $path, $this->cust, $body);
            $this->assertNotSame(500, $r->response()->getStatusCode(), "$method $path");
            $this->assertSame([], LeakScanner::find($this->json($r)), "$method $path leaks");
        }
        $this->api('POST', "/api/v1/orders/$no/cancel", $this->cust)->assertStatus(200);
    }

    public function testPublicPricesAreIntegersOnTheStepGrid(): void
    {
        $list = $this->json($this->api('GET', '/api/v1/products?per_page=50'))['data'];
        $this->assertNotEmpty($list);
        foreach ($list as $p) {
            $this->assertIsInt($p['price_sdg']);
            $this->assertSame(0, $p['price_sdg'] % 5000, 'price_sdg is on the rounding grid');
            if ($p['compare_at_sdg'] !== null) {
                $this->assertIsInt($p['compare_at_sdg']);
            }
        }
    }
}
