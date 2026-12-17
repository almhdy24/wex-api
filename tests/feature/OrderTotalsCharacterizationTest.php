<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Models\ProductModel;
use App\Models\UserModel;
use App\Services\CartQuoteService;
use App\Services\SettingService;
use App\Services\TokenService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Characterization of the CURRENT order money maths (pre-coupon): fixed rate/step/discount, exact SDG
 * amounts for subtotal, discount (floored), delivery fee and rounded total; quote == order.
 * Locks behaviour so the coupon feature cannot change totals for orders without a coupon.
 *
 * @internal
 */
final class OrderTotalsCharacterizationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $token = '';

    protected function setUp(): void
    {
        parent::setUp();
        \Tests\Support\Concerns\OpenOrders::close();
        $s = new SettingService();
        $s->set('exchange_rate_sdg', '3000');
        $s->set('price_rounding_step', '100');
        $s->set('app_discount_percent', '3');
        $db = \Config\Database::connect();
        $db->table('products')->where('id', 1)->update(['price_aed' => 1234, 'stock_quantity' => 20, 'is_active' => 1]);
        $db->table('products')->where('id', 9)->update(['price_aed' => 37, 'stock_quantity' => 20, 'is_active' => 1]);
        $u = (new UserModel())->where('email', 'order_cust@example.com')->first()
            ?? (new UserModel())->where('role', 'customer')->first();
        $this->token = (new TokenService())->generateAccessToken($u)['access_token'];
    }

    /** @return array<string,mixed> */
    private function order(array $payload): array
    {
        $r = $this->withHeaders(['Authorization' => 'Bearer ' . $this->token, 'Content-Type' => 'application/json'])
            ->withBody(json_encode($payload))->post('/api/v1/orders');
        $r->assertStatus(201);
        return json_decode($r->getJSON(), true)['data'];
    }

    public function testQuoteBatchesProductsInCartOrder(): void
    {
        $reads = 0;
        $capture = true;
        \CodeIgniter\Events\Events::on('DBQuery', static function ($query) use (&$reads, &$capture): void {
            if ($capture && preg_match('/\bFROM\s+["`]?products\b/i', $query->getQuery())) {
                $reads++;
            }
        });
        $items = [
            ['product_id' => 9, 'quantity' => 4],
            ['product_id' => 999999, 'quantity' => 1],
            ['product_id' => 1, 'quantity' => 1],
            ['product_id' => 9, 'quantity' => 6],
        ];
        $quote = (new CartQuoteService())->quote($items);
        $capture = false;
        $this->assertSame([9, 999999, 1], array_column($quote['items'], 'product_id'));
        $this->assertSame([10, 1, 1], array_column($quote['items'], 'quantity'));
        $this->assertSame([true, false, true], array_column($quote['items'], 'available'));
        $this->assertSame(4812000, $quote['subtotal_sdg']);
        $this->assertSame(1, $reads);
    }

    public function testQuantityLimitAppliesToConsolidatedQuoteAndOrder(): void
    {
        $items = [['product_id' => 1, 'quantity' => 6], ['product_id' => 1, 'quantity' => 5]];
        foreach (['cart/quote', 'orders'] as $path) {
            $r = $this->withHeaders(['Authorization' => 'Bearer ' . $this->token, 'Content-Type' => 'application/json'])
                ->withBody(json_encode(['order_type' => 'pickup', 'contact_phone' => '0912345678', 'items' => $items]))
                ->post('/api/v1/' . $path);
            $r->assertStatus(422);
            $this->assertArrayHasKey('quantity', json_decode($r->getJSON(), true)['error']['fields']);
        }
        $this->assertSame(20, (int) (new ProductModel())->find(1)->stock_quantity);
    }

    public function testPickupTotalsAreExact(): void
    {
        // unit 1234*3000=3,702,000 ; x2 = 7,404,000 ; after-discount 7,404,000 x 97% = 7,181,880 -> grid 7,181,900 ; discount = difference = 222,100 ; total 7,181,900 (Round C: discount follows the grid)
        $o = $this->order(['order_type' => 'pickup', 'contact_phone' => '0912345678', 'items' => [['product_id' => 1, 'quantity' => 2]]]);
        $this->assertSame(7404000, $o['subtotal_sdg']);
        $this->assertSame(222100, $o['discount_sdg']);
        $this->assertSame(0, $o['delivery_fee_sdg']);
        $this->assertSame(7181900, $o['total_sdg']);
        $this->assertArrayNotHasKey('subtotal_aed', $o);
        $this->assertArrayNotHasKey('rate_sdg_snapshot', $o);
    }

    public function testDeliveryAndRoundingAreExact(): void
    {
        // 37*3000=111,000 ; after-discount 107,670 -> grid 107,700 ; discount 3,300 ; + fee 5,000 = 112,700
        $o = $this->order(['order_type' => 'delivery', 'shipping_zone_id' => 1, 'delivery_address' => 'الخرطوم، شارع الستين',
            'contact_phone' => '0912345678', 'items' => [['product_id' => 9, 'quantity' => 1]]]);
        $this->assertSame(111000, $o['subtotal_sdg']);
        $this->assertSame(3300, $o['discount_sdg']);
        $this->assertSame(5000, $o['delivery_fee_sdg']);
        $this->assertSame(112700, $o['total_sdg']);
    }

    public function testQuoteMatchesOrderForSameCart(): void
    {
        $items = [['product_id' => 1, 'quantity' => 1], ['product_id' => 9, 'quantity' => 3]];
        $q = (new CartQuoteService())->quote($items, 'delivery', 1);
        $o = $this->order(['order_type' => 'delivery', 'shipping_zone_id' => 1, 'delivery_address' => 'الخرطوم، شارع الستين',
            'contact_phone' => '0912345678', 'items' => $items]);
        foreach (['subtotal_sdg', 'discount_sdg', 'delivery_fee_sdg', 'total_sdg'] as $k) {
            $this->assertSame($q[$k], $o[$k], $k);
        }
    }

    public function testQuoteNeverExposesAed(): void
    {
        $q = (new CartQuoteService())->quote([['product_id' => 1, 'quantity' => 1]]);
        $this->assertStringNotContainsStringIgnoringCase('aed', json_encode($q));
    }
}
