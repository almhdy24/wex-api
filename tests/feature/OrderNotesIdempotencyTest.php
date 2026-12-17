<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/** Customer note sanitising, pickup/delivery rules and Idempotency-Key replay. @internal */
final class OrderNotesIdempotencyTest extends CIUnitTestCase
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

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->tokenFor($this->makeUser('on_a@example.com'));
        $this->b = $this->tokenFor($this->makeUser('on_b@example.com'));
        $db = \Config\Database::connect();
        $db->table('products')->where('id', 1)->update(['stock_quantity' => 50, 'is_active' => 1]);
        // isolation: earlier tests of this class leave unpaid orders that would hit the open-order cap
        $db->table('orders')->whereIn('user_id', [(int) $this->makeUser('on_a@example.com')->id, (int) $this->makeUser('on_b@example.com')->id])
            ->whereIn('status', ['pending_payment', 'payment_review'])->update(['status' => 'cancelled']);
    }

    private function body(array $over = []): array
    {
        return $over + ['order_type' => 'pickup', 'contact_phone' => '0912345678', 'items' => [['product_id' => 1, 'quantity' => 1]]];
    }

    private function stock(): int
    {
        return (int) \Config\Database::connect()->table('products')->where('id', 1)->get()->getRow()->stock_quantity;
    }

    public function testNoteIsSanitisedAndCapped(): void
    {
        $note = "<script>alert(1)</script>مرحباً\x00  بكم\n\n\n\nشكراً" . str_repeat('ا', 700);
        $r = $this->api('POST', '/api/v1/orders', $this->a, $this->body(['customer_notes' => $note]));
        $r->assertStatus(201);
        $n = $this->json($r)['data']['customer_note'];
        $this->assertStringNotContainsString('<', $n);
        $this->assertStringNotContainsString("\x00", $n);
        $this->assertStringNotContainsString("\n\n\n", $n);
        $this->assertLessThanOrEqual(500, mb_strlen($n));
    }

    public function testEmptyOrNonStringNoteBecomesNull(): void
    {
        $r = $this->api('POST', '/api/v1/orders', $this->a, $this->body(['customer_notes' => '   ']));
        $this->assertNull($this->json($r)['data']['customer_note']);
        $r = $this->api('POST', '/api/v1/orders', $this->a, $this->body(['customer_notes' => ['x']]));
        $r->assertStatus(201);
        $this->assertNull($this->json($r)['data']['customer_note']);
    }

    public function testDeliveryNeedsActiveZoneAndAddress(): void
    {
        $r = $this->api('POST', '/api/v1/orders', $this->a, $this->body(['order_type' => 'delivery']));
        $r->assertStatus(422);
        $this->assertArrayHasKey('shipping_zone_id', $this->json($r)['error']['fields']);
        $r = $this->api('POST', '/api/v1/orders', $this->a, $this->body(['order_type' => 'delivery', 'shipping_zone_id' => 1]));
        $r->assertStatus(422);
        $this->assertArrayHasKey('delivery_address', $this->json($r)['error']['fields']);
        $r = $this->api('POST', '/api/v1/orders', $this->a, $this->body(['order_type' => 'other']));
        $r->assertStatus(422);
    }

    public function testReplayReturnsOriginalAndReservesStockOnce(): void
    {
        $key = 'idem-' . bin2hex(random_bytes(8));
        $before = $this->stock();
        $r1 = $this->api('POST', '/api/v1/orders', $this->a, $this->body(), ['Idempotency-Key' => $key]);
        $r2 = $this->api('POST', '/api/v1/orders', $this->a, $this->body(), ['Idempotency-Key' => $key]);
        $r1->assertStatus(201);
        $this->assertSame($this->json($r1)['data']['order_number'], $this->json($r2)['data']['order_number']);
        $this->assertSame($before - 1, $this->stock());
    }

    /** R-06 */
    public function testReplayAddsHeaderAndDifferentBodyIsRejected(): void
    {
        $key = 'idem-' . bin2hex(random_bytes(8));
        \Config\Services::resetSingle('response');
        $first = $this->api('POST', '/api/v1/orders', $this->a, $this->body(), ['Idempotency-Key' => $key]);
        $first->assertStatus(201);
        $this->assertSame('', $first->response()->getHeaderLine('Idempotent-Replayed'));
        $again = $this->api('POST', '/api/v1/orders', $this->a, $this->body(), ['Idempotency-Key' => $key]);
        $this->assertSame('true', $again->response()->getHeaderLine('Idempotent-Replayed'));

        $before = $this->stock();
        $other = $this->api('POST', '/api/v1/orders', $this->a, $this->body(['items' => [['product_id' => 1, 'quantity' => 3]]]), ['Idempotency-Key' => $key]);
        $other->assertStatus(409);
        $this->assertSame('IDEMPOTENCY_KEY_REUSED', $this->json($other)['error']['code']);
        $this->assertSame($before, $this->stock());
    }

    private function afterMissedLookup(): \App\Services\OrderService
    {
        // Model a second request whose preflight ran before the winning commit.
        return new class extends \App\Services\OrderService {
            private bool $first = true;

            protected function findByIdempotencyKey(int $userId, string $key): ?\App\Entities\Order
            {
                if ($this->first) {
                    $this->first = false;
                    return null;
                }
                return parent::findByIdempotencyKey($userId, $key);
            }
        };
    }

    public function testLosingInsertRollsBackAndReplaysWinner(): void
    {
        $user = (int) $this->makeUser('on_a@example.com')->id;
        $body = $this->body(['idempotency_key' => bin2hex(random_bytes(12))]);
        $winner = (new \App\Services\OrderService())->createOrder($user, $body);
        $before = $this->stock();
        $retry = $this->afterMissedLookup()->createOrder($user, $body);
        $this->assertSame($before, $this->stock());
        $this->assertSame($winner['order_number'], $retry['order_number']);
        $this->assertTrue($retry['idempotent_replayed']);
        $body['items'][0]['quantity'] = 2;
        try {
            $this->afterMissedLookup()->createOrder($user, $body);
            $this->fail('A competing checkout with changed contents must conflict');
        } catch (\App\Exceptions\IdempotencyKeyReusedException) {
            $this->assertSame($before, $this->stock());
        }
    }

    public function testRejectedLineInsertRollsBackOrderAndStock(): void
    {
        $items = new class extends \App\Models\OrderItemModel {
            public function insert($row = null, bool $returnID = true)
            {
                return false;
            }
        };
        $orders = new \App\Services\OrderService(orderItems: $items);
        $user = (int) $this->makeUser('on_a@example.com')->id;
        $key = bin2hex(random_bytes(12));
        $before = $this->stock();
        try {
            $orders->createOrder($user, $this->body(['idempotency_key' => $key]));
            $this->fail('A rejected line must abort checkout');
        } catch (\RuntimeException) {
            $this->assertSame($before, $this->stock());
            $this->assertSame(0, \Config\Database::connect()->table('orders')->where('idempotency_key', $key)->countAllResults());
        }
    }

    /** R-05 */
    public function testOpenUnpaidOrdersAreCapped(): void
    {
        (new \App\Services\SettingService())->set('max_open_orders', '1');
        try {
            \Config\Database::connect()->table('orders')->where('user_id', (int) $this->makeUser('on_a@example.com')->id)->whereIn('status', ['pending_payment', 'payment_review'])->update(['status' => 'cancelled']);
            $this->api('POST', '/api/v1/orders', $this->a, $this->body())->assertStatus(201);
            $r = $this->api('POST', '/api/v1/orders', $this->a, $this->body());
            $r->assertStatus(409);
        } finally {
            (new \App\Services\SettingService())->set('max_open_orders', '10');
        }
    }

    public function testSameKeyForAnotherUserIsAnotherOrder(): void
    {
        $key = 'idem-' . bin2hex(random_bytes(8));
        $o1 = $this->json($this->api('POST', '/api/v1/orders', $this->a, $this->body(), ['Idempotency-Key' => $key]))['data']['order_number'];
        $o2 = $this->json($this->api('POST', '/api/v1/orders', $this->b, $this->body(), ['Idempotency-Key' => $key]))['data']['order_number'];
        $this->assertNotSame($o1, $o2);
    }

    public function testBadKeyIsRejected(): void
    {
        $r = $this->api('POST', '/api/v1/orders', $this->a, $this->body(), ['Idempotency-Key' => 'short']);
        $r->assertStatus(422);
        $this->assertArrayHasKey('idempotency_key', $this->json($r)['error']['fields']);
    }

    public function testUniqueIndexBlocksConcurrentDuplicate(): void
    {
        $key = 'idem-' . bin2hex(random_bytes(8));
        $this->api('POST', '/api/v1/orders', $this->a, $this->body(), ['Idempotency-Key' => $key])->assertStatus(201);
        $db = \Config\Database::connect();
        $row = (array) $db->table('orders')->where('idempotency_key', $key)->get()->getRow();
        unset($row['id']);
        $row['order_number'] = 'WEX-DUP-' . random_int(1000, 9999);
        $db->transBegin();
        $threw = false;
        try {
            $threw = $db->table('orders')->insert($row) === false;
        } catch (\Throwable) {
            $threw = true;
        }
        $db->transRollback();
        $this->assertTrue($threw, "unique (user_id, idempotency_key) must reject a duplicate");
    }

    public function testFailedTimelineRevertsCancellationAndStock(): void
    {
        $user = (int) $this->makeUser('on_a@example.com')->id;
        $order = (new \App\Services\OrderService())->createOrder($user, $this->body());
        $before = $this->stock();
        $events = $this->getMockBuilder(\App\Models\OrderEventModel::class)->onlyMethods(['insert'])->getMock();
        $events->method('insert')->willReturn(false);
        $service = new \App\Services\OrderService(orderEvents: $events);
        try {
            $service->cancelOrder($order['order_number'], $user);
            $this->fail('A rejected timeline write must abort the transaction');
        } catch (\RuntimeException $e) {
            $this->assertSame('Could not record order event', $e->getMessage());
        }
        $this->assertSame($before, $this->stock());
        $row = \Config\Database::connect()->table('orders')->where('order_number', $order['order_number'])->get()->getRow();
        $this->assertSame('pending_payment', $row->status);
    }
}
