<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Libraries\PromotionRules;
use App\Services\OrderStateMachine;
use App\Services\SettingService;
use App\Services\TrustPointsService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Wex;
use Tests\Support\Concerns\StoreFixtures;
use Tests\Support\Libraries\JsonSchemaLite;

/**
 * Cross-surface contract (docs/contracts/*.json): live public responses must match the schemas, and the public data
 * objects are additionalProperties:false, so a field added in the API without updating the schema fails here.
 * The web store, the admin and the app read the same files.
 *
 * @internal
 */
final class ContractSchemaTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    /** @var list<int> */
    private array $orderIds = [];
    private string $token = '';

    protected function setUp(): void
    {
        parent::setUp();
        \Tests\Support\Concerns\OpenOrders::close();
        $db = \Config\Database::connect();
        $db->table('products')->where('id', 1)->update(['price_aed' => 1234, 'stock_quantity' => 50, 'is_active' => 1]);
        $db->table('coupons')->where('code', 'T-CONTRACT')->delete();
        $db->table('coupons')->insert(['code' => 'T-CONTRACT', 'type' => 'percent', 'value' => 10, 'min_total' => 0, 'used_count' => 0, 'active' => 1, 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $this->token = $this->tokenFor($this->makeUser('contract_schema@example.com'));
    }

    protected function tearDown(): void
    {
        $db = \Config\Database::connect();
        if ($this->orderIds) {
            $db->table('order_items')->whereIn('order_id', $this->orderIds)->delete();
            $db->table('orders')->whereIn('id', $this->orderIds)->delete();
        }
        $db->table('coupons')->where('code', 'T-CONTRACT')->delete();
        $db->table('settings')->whereIn('key', ['recent_purchases_enabled'])->delete();
        parent::tearDown();
    }

    /** @return array<string,mixed> */
    private function schema(string $file): array
    {
        return json_decode((string) file_get_contents(ROOTPATH . 'docs/contracts/' . $file . '.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertValid(JsonSchemaLite $v, mixed $data, string $what): void
    {
        $this->assertSame([], $v->validate($data), $what . ' does not match its contract in docs/contracts');
    }

    private function data(string $method, string $path, ?string $token = null, ?array $body = null): mixed
    {
        return $this->json($this->api($method, $path, $token, $body))['data'];
    }

    public function testValidatorCatchesAnAddedField(): void
    {
        $promos = $this->data('GET', '/api/v1/promotions');
        $this->assertNotEmpty($promos);
        $v = JsonSchemaLite::forDefinition($this->schema('promotion'), 'promotion');
        $this->assertSame([], $v->validate($promos[0]));
        $this->assertNotSame([], $v->validate($promos[0] + ['new_field' => 1]), 'an extra field must fail the contract');
        unset($promos[0]['title']);
        $this->assertNotSame([], $v->validate($promos[0]), 'a missing field must fail the contract');
    }

    public function testPromotionsMatchTheContractAndTheEnumsMatchTheRules(): void
    {
        $s = $this->schema('promotion');
        $item = $s['definitions']['promotion']['properties'];
        $this->assertSame(PromotionRules::PLACEMENTS, $item['placement']['enum']);
        $this->assertSame(PromotionRules::ACTIONS, $item['action_type']['enum']);
        $this->assertSame(PromotionRules::LAYOUTS, $item['layout']['enum']);
        $this->assertSame(PromotionRules::THEMES, $item['theme']['enum']);
        foreach (['', '?placement=home_hero&platform=app', '?placement=home_strip&platform=web', '?placement=web_strip&platform=web'] as $q) {
            $this->assertValid(new JsonSchemaLite($s), $this->data('GET', '/api/v1/promotions' . $q), 'GET /promotions' . $q);
        }
    }

    public function testTrustPointsMatchTheContract(): void
    {
        $s = $this->schema('trust-point');
        $this->assertSame(TrustPointsService::TARGETS, $s['definitions']['trustPoint']['properties']['target']['enum']);
        $cfg = $this->data('GET', '/api/v1/app-config');
        $this->assertNotEmpty($cfg['trust_points']);
        $this->assertValid(new JsonSchemaLite($s), $cfg['trust_points'], 'app-config trust_points');
    }

    public function testNetworkConfigMatchesTheContract(): void
    {
        $s = $this->schema('app-config-network');
        $this->assertSame(array_keys(\App\Validation\Store\AppConfigSettingsRequest::NETWORK), array_values(array_diff(array_keys($s['properties']), ['probes'])));
        foreach (\App\Validation\Store\AppConfigSettingsRequest::NETWORK as $k => [, $min, $max]) {
            $this->assertSame([$min, $max], [$s['properties'][$k]['minimum'], $s['properties'][$k]['maximum']], $k);
        }
        $cfg = $this->data('GET', '/api/v1/app-config');
        $this->assertValid(new JsonSchemaLite($s), $cfg['network'], 'app-config network');
    }

    public function testShopProfileMatchesTheContract(): void
    {
        $v = new JsonSchemaLite($this->schema('shop'));
        $this->assertValid($v, $this->data('GET', '/api/v1/shop'), 'GET /shop');
        $snap = (new \ReflectionMethod(\App\Services\SnapshotService::class, 'payload'));
        $snap->setAccessible(true);
        $this->assertValid($v, $snap->invoke(new \App\Services\SnapshotService(), 'shop')['data'], 'shop snapshot');
    }

    public function testPagesMatchTheContract(): void
    {
        $s    = $this->schema('page');
        $list = $this->data('GET', '/api/v1/pages');
        $this->assertNotEmpty($list);
        foreach ($list as $item) {
            $this->assertValid(JsonSchemaLite::forDefinition($s, 'listItem'), $item, 'GET /pages item ' . $item['slug']);
        }
        $page = $this->data('GET', '/api/v1/pages/' . $list[0]['slug']);
        $this->assertValid(JsonSchemaLite::forDefinition($s, 'page'), $page, 'GET /pages/{slug}');
    }

    public function testRecentPurchasesMatchTheContract(): void
    {
        (new SettingService())->set('recent_purchases_enabled', '1');
        $db   = \Config\Database::connect();
        $user = $this->makeUser('contract_schema@example.com');
        $at   = gmdate('Y-m-d H:i:s', time() + 7200);
        $db->table('orders')->insert([
            'order_number' => 'WEX-CS-' . substr(md5((string) microtime(true)), 0, 8), 'user_id' => $user->id, 'status' => Wex::ORDER_STATUS_COMPLETED,
            'delivery_type' => Wex::DELIVERY_TYPE_PICKUP, 'delivery_phone' => '0912345678', 'rate_sdg_snapshot' => 750,
            'app_discount_percent_snapshot' => 0, 'subtotal_aed' => 100, 'subtotal_sdg' => 75000, 'discount_sdg' => 0, 'delivery_fee_sdg' => 0,
            'total_sdg' => 75000, 'ticker_hidden' => 0, 'lock_expires_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
        $this->orderIds[] = $id = (int) $db->insertID();
        $db->table('order_items')->insert(['order_id' => $id, 'product_id' => 1, 'product_name_snapshot' => 'Contract laptop', 'product_type_snapshot' => 'laptop', 'unit_price_aed' => 100, 'quantity' => 1, 'line_total_aed' => 100]);

        $feed = $this->data('GET', '/api/v1/recent-purchases');
        $this->assertNotEmpty($feed);
        $this->assertValid(new JsonSchemaLite($this->schema('recent-purchase')), $feed, 'GET /recent-purchases');
        (new SettingService())->set('recent_purchases_enabled', '0');
        $this->assertSame([], $this->data('GET', '/api/v1/recent-purchases'));
    }

    public function testCouponQuoteMatchesTheContractForEveryOutcome(): void
    {
        $v     = new JsonSchemaLite($this->schema('coupon-quote'));
        $items = [['product_id' => 1, 'quantity' => 1]];
        $none  = $this->data('POST', '/api/v1/cart/quote', null, ['items' => $items]);
        $good  = $this->data('POST', '/api/v1/cart/quote', null, ['items' => $items, 'coupon_code' => 'T-CONTRACT']);
        $bad   = $this->data('POST', '/api/v1/cart/quote', null, ['items' => $items, 'coupon_code' => 'NO-SUCH-CODE']);
        $this->assertNull($none['coupon']);
        $this->assertTrue($good['coupon']['valid']);
        $this->assertFalse($bad['coupon']['valid']);
        foreach (['no coupon' => $none, 'valid coupon' => $good, 'rejected coupon' => $bad] as $what => $q) {
            $this->assertValid($v, $q, 'quote with ' . $what);
        }
        $this->assertSame($good['subtotal_sdg'] - $good['discount_sdg'] - $good['coupon_discount_sdg'] + $good['delivery_fee_sdg'], $good['total_sdg'], 'total = what the server applies');
        $this->assertSame($good['coupon']['discount_sdg'], $good['coupon_discount_sdg']);
        $this->assertSame(0, $bad['coupon_discount_sdg']);
    }

    public function testOrderStatusesMatchTheContractAndTheStateMachine(): void
    {
        $s = $this->schema('order-statuses');
        $this->assertSame(Wex::ORDER_STATUSES, $s['definitions']['status']['enum']);
        foreach (Wex::ORDER_STATUSES as $st) {
            $this->assertSame(OrderStateMachine::getStatusLabel($st), $s['x-labels'][$st], "label of {$st}");
        }
        $this->assertCount(count(Wex::ORDER_STATUSES), $s['x-labels']);

        $order = $this->data('POST', '/api/v1/orders', $this->token, ['order_type' => 'pickup', 'contact_phone' => '0912345678', 'items' => [['product_id' => 1, 'quantity' => 1]]]);
        $v     = JsonSchemaLite::forDefinition($s, 'orderStatus');
        $this->assertValid($v, $order, 'order status in POST /orders');
        $this->assertSame($s['x-labels'][$order['status']], $order['status_label']);
        foreach ($this->data('GET', '/api/v1/orders', $this->token) as $o) {
            $this->assertValid($v, $o, 'order status in GET /orders');
            $this->assertSame($s['x-labels'][$o['status']], $o['status_label']);
        }
    }
}
