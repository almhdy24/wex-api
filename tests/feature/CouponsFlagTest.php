<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Services\SettingService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/**
 * Round C.5 (d): the `coupons` feature flag (default ON: both clients already have the checkout field and the
 * order-detail line) is enforced by the server. Off = /app-config says so, quote shows no discount, validate and
 * order creation refuse the code, so no client can use a coupon the admin switched off.
 *
 * @internal
 */
final class CouponsFlagTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $token = '';

    protected function setUp(): void
    {
        parent::setUp();
        \Tests\Support\Concerns\OpenOrders::close();
        $db = \Config\Database::connect();
        $db->table('products')->where('id', 1)->update(['price_aed' => 1234, 'stock_quantity' => 50, 'is_active' => 1]);
        $db->table('coupons')->where('code', 'T-FLAG')->delete();
        $db->table('coupons')->insert(['code' => 'T-FLAG', 'type' => 'percent', 'value' => 10, 'min_total' => 0, 'used_count' => 0, 'active' => 1, 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $this->token = $this->tokenFor($this->makeUser('cp_flag@example.com'));
    }

    protected function tearDown(): void
    {
        (new SettingService())->set('feature_flags', '');
        \Config\Database::connect()->table('coupons')->where('code', 'T-FLAG')->delete();
        parent::tearDown();
    }

    private function flagOff(): void
    {
        (new SettingService())->set('feature_flags', json_encode(['coupons' => false]));
    }

    private function quote(): array
    {
        return $this->json($this->api('POST', '/api/v1/cart/quote', null, ['items' => [['product_id' => 1, 'quantity' => 1]], 'coupon_code' => 'T-FLAG']))['data'];
    }

    public function testOnByDefault(): void
    {
        $cfg = $this->json($this->api('GET', '/api/v1/app-config'))['data'];
        $this->assertTrue($cfg['feature_flags']['coupons']);
        $q = $this->quote();
        $this->assertTrue($q['coupon']['valid']);
        $this->assertGreaterThan(0, $q['coupon_discount_sdg']);
    }

    public function testOffRefusesEveryCustomerPath(): void
    {
        $this->flagOff();
        $cfg = $this->json($this->api('GET', '/api/v1/app-config'))['data'];
        $this->assertFalse($cfg['feature_flags']['coupons']);

        $q = $this->quote();
        $this->assertFalse($q['coupon']['valid']);
        $this->assertSame(0, $q['coupon_discount_sdg']);

        $this->api('POST', '/api/v1/coupons/validate', $this->token, ['items' => [['product_id' => 1, 'quantity' => 1]], 'order_type' => 'pickup', 'code' => 'T-FLAG'])->assertStatus(422);

        $r = $this->api('POST', '/api/v1/orders', $this->token, ['order_type' => 'pickup', 'contact_phone' => '0912345678', 'items' => [['product_id' => 1, 'quantity' => 1]], 'coupon_code' => 'T-FLAG']);
        $r->assertStatus(422);
        $this->assertArrayHasKey('coupon_code', $this->json($r)['error']['fields']);
        $this->assertSame(0, (int) \Config\Database::connect()->table('coupons')->where('code', 'T-FLAG')->get()->getRow()->used_count, 'no use was claimed');
    }
}
