<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/** Round C 5.4: POST /admin/orders/{no}/extend-lock {hours: 1|2|4}, audited, only for open orders, notifies the customer. @internal */
final class ExtendLockTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $cust  = '';
    private string $admin = '';

    protected function setUp(): void
    {
        parent::setUp();
        \Tests\Support\Concerns\OpenOrders::close();
        $this->cust  = $this->tokenFor($this->makeUser('xlock_cust@example.com'));
        $this->admin = $this->tokenFor($this->makeUser('admin@wextechnology.com', 'admin'));
        \Config\Database::connect()->table('products')->where('id', 4)->update(['stock_quantity' => 10, 'is_active' => 1]);
        (new \App\Services\SettingService())->set('orders_enabled', '1');
    }

    private function place(): string
    {
        $r = $this->api('POST', '/api/v1/orders', $this->cust, ['order_type' => 'pickup', 'contact_phone' => '0912345678', 'items' => [['product_id' => 4, 'quantity' => 1]]], ['Idempotency-Key' => 'xl-' . bin2hex(random_bytes(6))]);
        $r->assertStatus(201);

        return $this->json($r)['data']['order_number'];
    }

    private function expiry(string $no): int
    {
        return (int) strtotime(\Config\Database::connect()->table('orders')->where('order_number', $no)->get()->getRow()->lock_expires_at . ' UTC');
    }

    public function testExtendsAuditsAndNotifies(): void
    {
        $no = $this->place();
        $before = $this->expiry($no);
        $r = $this->api('POST', "/api/v1/admin/orders/{$no}/extend-lock", $this->admin, ['hours' => 2]);
        $r->assertStatus(200);
        $this->assertSame($before + 2 * 3600, $this->expiry($no));

        $db = \Config\Database::connect();
        $order = $db->table('orders')->where('order_number', $no)->get()->getRow();
        $audit = $db->table('audit_logs')->where('action', 'order_lock_extended')->where('entity_id', $order->id)->countAllResults();
        $this->assertSame(1, $audit);
        $n = $db->table('notifications')->where('order_id', $order->id)->where('type', 'price_lock_extended')->get()->getRow();
        $this->assertNotNull($n);
        $this->assertMatchesRegularExpression('/^تم تمديد مدة تثبيت السعر حتى \d{2}(:\d{2}| \d{2}:\d{2}|\/\d{2} \d{2}:\d{2})\.$/u', $n->body);
        $this->assertStringContainsString(\App\Services\OrderService::khartoumClock(gmdate('Y-m-d H:i:s', $this->expiry($no))), $n->body);
    }

    public function testOnlyOneTwoOrFourHours(): void
    {
        $no = $this->place();
        foreach ([0, 3, 5, 24, 'x', null] as $h) {
            $r = $this->api('POST', "/api/v1/admin/orders/{$no}/extend-lock", $this->admin, ['hours' => $h]);
            $r->assertStatus(422);
            $this->assertArrayHasKey('hours', $this->json($r)['error']['fields']);
        }
        foreach ([1, 4] as $h) {
            $this->api('POST', "/api/v1/admin/orders/{$no}/extend-lock", $this->admin, ['hours' => $h])->assertStatus(200);
        }
    }

    public function testOnlyAwaitingPaymentOrReceiptReview(): void
    {
        $no = $this->place();
        $db = \Config\Database::connect();
        $db->table('orders')->where('order_number', $no)->update(['status' => 'payment_review']);
        $this->api('POST', "/api/v1/admin/orders/{$no}/extend-lock", $this->admin, ['hours' => 1])->assertStatus(200);
        foreach (['confirmed', 'completed', 'cancelled'] as $st) {
            $db->table('orders')->where('order_number', $no)->update(['status' => $st]);
            $this->api('POST', "/api/v1/admin/orders/{$no}/extend-lock", $this->admin, ['hours' => 1])->assertStatus(409);
        }
    }

    public function testCustomerCannotExtend(): void
    {
        $no = $this->place();
        $this->api('POST', "/api/v1/admin/orders/{$no}/extend-lock", $this->cust, ['hours' => 1])->assertStatus(403);
        $this->api('POST', '/api/v1/admin/orders/WEX-000000-0000/extend-lock', $this->admin, ['hours' => 1])->assertStatus(404);
    }
}
