<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Enums\CouponType;
use App\Services\CouponService;
use App\Services\SettingService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/** Coupon rules, order money with coupons, limits, expiry, release on cancel, admin CRUD. @internal */
final class CouponsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $a = '';
    private string $b = '';
    private string $admin = '';
    private int $aId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        \Tests\Support\Concerns\OpenOrders::close();
        $s = new SettingService();
        $s->set('exchange_rate_sdg', '3000');
        $s->set('price_rounding_step', '100');
        $s->set('app_discount_percent', '3');
        $db = \Config\Database::connect();
        $db->table('products')->where('id', 1)->update(['price_aed' => 1234, 'stock_quantity' => 50, 'is_active' => 1]);
        $ua = $this->makeUser('cp_a@example.com');
        $ub = $this->makeUser('cp_b@example.com');
        $this->aId = (int) $ua->id;
        $this->a = $this->tokenFor($ua);
        $this->b = $this->tokenFor($ub);
        $adm = (new \App\Models\UserModel())->where('role', 'admin')->first();
        $this->admin = $this->tokenFor($adm);
        $ids = array_column($db->table('coupons')->select('id')->like('code', 'T-', 'after')->get()->getResultArray(), 'id');
        if ($ids) {
            $db->table('coupon_redemptions')->whereIn('coupon_id', $ids)->delete();
            $db->table('coupons')->whereIn('id', $ids)->delete();
        }
    }

    private function coupon(string $code, array $over = []): int
    {
        $row = array_merge([
            'code' => $code, 'type' => 'percent', 'value' => 10, 'min_total' => 0, 'max_uses' => null, 'used_count' => 0,
            'per_user_limit' => null, 'starts_at' => null, 'ends_at' => null, 'active' => 1,
            'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s'),
        ], $over);
        $db = \Config\Database::connect();
        $db->table('coupons')->insert($row);
        return (int) $db->insertID();
    }

    private function place(string $token, ?string $code, array $extra = [])
    {
        $p = ['order_type' => 'pickup', 'contact_phone' => '0912345678', 'items' => [['product_id' => 1, 'quantity' => 1]]] + $extra;
        if ($code !== null) {
            $p['coupon_code'] = $code;
        }
        return $this->api('POST', '/api/v1/orders', $token, $p);
    }

    private function used(int $id): int
    {
        return (int) \Config\Database::connect()->table('coupons')->where('id', $id)->get()->getRow()->used_count;
    }

    public function testPercentCouponAppliesOnTopOfAppDiscount(): void
    {
        $this->coupon('T-PCT');
        $r = $this->place($this->a, 't-pct');            // code is normalised
        $r->assertStatus(201);
        $o = $this->json($r)['data'];
        $this->assertSame(3702000, $o['subtotal_sdg']);
        $this->assertSame(111100, $o['discount_sdg']);    // app discount unchanged
        $this->assertSame(359100, $o['coupon_discount_sdg']);
        $this->assertSame('T-PCT', $o['coupon_code']);
        $this->assertSame(3231800, $o['total_sdg']);
        $this->assertSame(3231800, $o['bank_details']['amount_sdg']);
    }

    public function testFixedCouponAndNeverZeroesTheOrder(): void
    {
        $this->coupon('T-FIX', ['type' => 'fixed', 'value' => 50000]);
        $o = $this->json($this->place($this->a, 'T-FIX'))['data'];
        $this->assertSame(50000, $o['coupon_discount_sdg']);
        $this->assertSame(3540900, $o['total_sdg']);
        $this->assertSame(1, CouponType::Fixed->discount(999999, 2)); // base 2 -> at most 1 off
        $this->assertSame(0, CouponType::Fixed->discount(10, 1));
    }

    public function testQuoteShowsCouponAndEqualsOrder(): void
    {
        $this->coupon('T-Q');
        $q = $this->json($this->api('POST', '/api/v1/cart/quote', null, ['items' => [['product_id' => 1, 'quantity' => 1]], 'coupon_code' => 'T-Q']))['data'];
        $this->assertTrue($q['coupon']['valid']);
        $this->assertSame(359100, $q['coupon_discount_sdg']);
        $this->assertSame(3231800, $q['total_sdg']);
        $bad = $this->json($this->api('POST', '/api/v1/cart/quote', null, ['items' => [['product_id' => 1, 'quantity' => 1]], 'coupon_code' => 'T-NOPE']))['data'];
        $this->assertFalse($bad['coupon']['valid']);
        $this->assertSame(0, $bad['coupon_discount_sdg']);
        $this->assertSame(3590900, $bad['total_sdg']);   // same as a no-coupon quote
        $this->assertStringNotContainsStringIgnoringCase('aed', json_encode($q));
    }

    public function testValidateEndpoint(): void
    {
        $this->coupon('T-VAL', ['min_total' => 9000000]);
        $items = [['product_id' => 1, 'quantity' => 1]];
        $this->api('POST', '/api/v1/coupons/validate', null, ['code' => 'T-VAL', 'items' => $items])->assertStatus(401);
        $r = $this->api('POST', '/api/v1/coupons/validate', $this->a, ['code' => 'T-VAL', 'items' => $items]);
        $r->assertStatus(422);
        $this->assertArrayHasKey('coupon_code', $this->json($r)['error']['fields']);
        $this->coupon('T-OK');
        $this->api('POST', '/api/v1/coupons/validate', $this->a, ['code' => 'T-OK', 'items' => $items])->assertStatus(200);
    }

    public function testMinTotalExpiryWindowInactive(): void
    {
        $this->coupon('T-MIN', ['min_total' => 9000000]);
        $this->coupon('T-OLD', ['ends_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
        $this->coupon('T-SOON', ['starts_at' => gmdate('Y-m-d H:i:s', time() + 3600)]);
        $this->coupon('T-OFF', ['active' => 0]);
        $stockBefore = (int) \Config\Database::connect()->table('products')->where('id', 1)->get()->getRow()->stock_quantity;
        foreach (['T-MIN', 'T-OLD', 'T-SOON', 'T-OFF', 'T-NONE'] as $code) {
            $r = $this->place($this->a, $code);
            $r->assertStatus(422);
            $this->assertArrayHasKey('coupon_code', $this->json($r)['error']['fields'], $code);
        }
        // Failed orders left no stock reservation and no redemption behind (single transaction).
        $this->assertSame($stockBefore, (int) \Config\Database::connect()->table('products')->where('id', 1)->get()->getRow()->stock_quantity);
        $this->assertSame(0, \Config\Database::connect()->table('coupon_redemptions')->where('user_id', $this->aId)->countAllResults());
    }

    /** R-11: the reason for a refusal is not an oracle for code guessing. */
    public function testRefusalsAreIndistinguishable(): void
    {
        $this->coupon('T-OLD2', ['ends_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
        $this->coupon('T-OFF2', ['active' => 0]);
        $items = [['product_id' => 1, 'quantity' => 1]];
        $msgs = [];
        foreach (['T-OLD2', 'T-OFF2', 'T-GHOST'] as $code) {
            $r = $this->api('POST', '/api/v1/cart/quote', null, ['items' => $items, 'coupon_code' => $code]);
            $q = $this->json($r)['data']['coupon'];
            $this->assertFalse($q['valid']);
            $msgs[] = [$q['reason'], $q['message']];
        }
        $this->assertSame($msgs[0], $msgs[1]);
        $this->assertSame($msgs[0], $msgs[2]);
        // anonymous visitors never learn a minimum total either
        $this->coupon('T-MIN2', ['min_total' => 9000000]);
        $anon = $this->json($this->api('POST', '/api/v1/cart/quote', null, ['items' => $items, 'coupon_code' => 'T-MIN2']))['data']['coupon'];
        $this->assertSame($msgs[0], [$anon['reason'], $anon['message']]);
    }

    public function testMaxUsesIsEnforcedAcrossUsers(): void
    {
        $id = $this->coupon('T-MAX', ['max_uses' => 1]);
        $this->place($this->a, 'T-MAX')->assertStatus(201);
        $r = $this->place($this->b, 'T-MAX');
        $r->assertStatus(422);
        $this->assertSame(1, $this->used($id));
    }

    public function testPerUserLimit(): void
    {
        $id = $this->coupon('T-USER', ['per_user_limit' => 1]);
        $this->place($this->a, 'T-USER')->assertStatus(201);
        $this->place($this->a, 'T-USER')->assertStatus(422);
        $this->place($this->b, 'T-USER')->assertStatus(201);
        $this->assertSame(2, $this->used($id));
    }

    public function testRollbackReleasesClaimedUse(): void
    {
        $id = $this->coupon('T-RB', ['max_uses' => 1]);
        $db = \Config\Database::connect();
        $db->transBegin();
        (new CouponService())->redeem('T-RB', $this->aId, 3702000, 3591000);
        $this->assertSame(1, $this->used($id));
        $db->transRollback();
        $this->assertSame(0, $this->used($id));
    }

    public function testCancelGivesTheUseBackOnce(): void
    {
        $id = $this->coupon('T-CAN', ['max_uses' => 1, 'per_user_limit' => 1]);
        $o = $this->json($this->place($this->a, 'T-CAN'))['data'];
        $this->assertSame(1, $this->used($id));
        $this->api('POST', '/api/v1/orders/' . $o['order_number'] . '/cancel', $this->a, [])->assertStatus(200);
        $this->assertSame(0, $this->used($id));
        (new CouponService())->releaseForOrder((int) \Config\Database::connect()->table('orders')->where('order_number', $o['order_number'])->get()->getRow()->id); // idempotent
        $this->assertSame(0, $this->used($id));
        $this->place($this->a, 'T-CAN')->assertStatus(201);     // usable again by the same user
        $this->assertSame(1, $this->used($id));
    }

    public function testIdempotentReplayDoesNotConsumeASecondUse(): void
    {
        $id = $this->coupon('T-IDEM', ['max_uses' => 5]);
        $h = ['Idempotency-Key' => 'cpn-' . bin2hex(random_bytes(8))];
        $p = ['order_type' => 'pickup', 'contact_phone' => '0912345678', 'items' => [['product_id' => 1, 'quantity' => 1]], 'coupon_code' => 'T-IDEM'];
        $r1 = $this->api('POST', '/api/v1/orders', $this->a, $p, $h);
        $r2 = $this->api('POST', '/api/v1/orders', $this->a, $p, $h);
        $this->assertSame($this->json($r1)['data']['order_number'], $this->json($r2)['data']['order_number']);
        $this->assertSame(1, $this->used($id));
    }

    public function testAdminCrudAndAccess(): void
    {
        $this->api('GET', '/api/v1/admin/coupons', $this->a)->assertStatus(403);
        $r = $this->api('POST', '/api/v1/admin/coupons', $this->admin, ['code' => 't-adm', 'type' => 'percent', 'value' => 15, 'max_uses' => 3]);
        $r->assertStatus(201);
        $c = $this->json($r)['data'];
        $this->assertSame('T-ADM', $c['code']);
        $this->api('POST', '/api/v1/admin/coupons', $this->admin, ['code' => 'T-ADM', 'type' => 'percent', 'value' => 15])->assertStatus(409);
        $bad = $this->api('POST', '/api/v1/admin/coupons', $this->admin, ['code' => 'x', 'type' => 'percent', 'value' => 150]);
        $bad->assertStatus(422);
        $this->assertArrayHasKey('code', $this->json($bad)['error']['fields']);
        $this->api('PATCH', '/api/v1/admin/coupons/' . $c['id'], $this->admin, ['active' => false])->assertStatus(200);
        $this->place($this->a, 'T-ADM')->assertStatus(422);
        $this->api('PATCH', '/api/v1/admin/coupons/' . $c['id'], $this->admin, ['active' => true, 'ends_at' => '2020-01-01T00:00:00Z'])->assertStatus(200);
        $this->place($this->a, 'T-ADM')->assertStatus(422);
        $this->api('DELETE', '/api/v1/admin/coupons/' . $c['id'], $this->admin)->assertStatus(200);
        $this->api('GET', '/api/v1/admin/coupons/' . $c['id'], $this->admin)->assertStatus(404);
    }
}
