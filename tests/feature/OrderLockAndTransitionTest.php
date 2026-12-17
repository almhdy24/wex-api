<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Services\PaymentProofService;
use App\Services\SettingService;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/**
 * Phase 1.7: illegal transitions are rejected over HTTP with the error contract and never touch stock;
 * an expired price lock cannot be revived, uploaded against, or approved; a placed order keeps its prices.
 *
 * @internal
 */
final class OrderLockAndTransitionTest extends CIUnitTestCase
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
    private const PID = 4;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cust  = $this->tokenFor($this->makeUser('lock_cust@example.com'));
        $this->admin = $this->tokenFor($this->makeUser('admin@wextechnology.com', 'admin'));
        \Config\Database::connect()->table('products')->where('id', self::PID)->update(['stock_quantity' => 10, 'is_active' => 1]);
    }

    private function stock(): int
    {
        return (int) \Config\Database::connect()->table('products')->where('id', self::PID)->get()->getRow()->stock_quantity;
    }

    private function place(int $qty = 2): string
    {
        $r = $this->api('POST', '/api/v1/orders', $this->cust, ['order_type' => 'pickup', 'contact_phone' => '0912345678', 'items' => [['product_id' => self::PID, 'quantity' => $qty]]], ['Idempotency-Key' => 'lk-' . bin2hex(random_bytes(6))]);
        $r->assertStatus(201);

        return $this->json($r)['data']['order_number'];
    }

    private function setStatus(string $no, string $status): void
    {
        \Config\Database::connect()->table('orders')->where('order_number', $no)->update(['status' => $status]);
    }

    private function expireLock(string $no): void
    {
        \Config\Database::connect()->table('orders')->where('order_number', $no)->update(['lock_expires_at' => gmdate('Y-m-d H:i:s', time() - 3600)]);
    }

    private function patch(string $no, string $status)
    {
        return $this->api('PATCH', "/api/v1/admin/orders/{$no}/status", $this->admin, ['status' => $status]);
    }

    public function testIllegalTransitionsAreRejectedWithContractAndStockUntouched(): void
    {
        $no = $this->place(2);
        $this->assertSame(8, $this->stock());
        // pending_payment cannot jump to ready/out/completed; pickup cannot go out_for_delivery
        foreach (['completed', 'ready_for_pickup', 'out_for_delivery', 'pending_payment'] as $bad) {
            $res = $this->patch($no, $bad);
            $res->assertStatus(409);
            $j = $this->json($res);
            $this->assertSame('CONFLICT', $j['error']['code'], $bad);
            $this->assertNotSame('', $j['error']['request_id']);
        }
        $this->assertSame(8, $this->stock(), 'rejected transitions must not move stock');
        $this->assertSame('pending_payment', \Config\Database::connect()->table('orders')->where('order_number', $no)->get()->getRow()->status);
    }

    /** R-07 */
    public function testStatusPatchValidatesItsPayload(): void
    {
        $no = $this->place(1);
        foreach ([['status' => ['x']], ['status' => 'bogus'], [], ['status' => 'cancelled', 'note' => ['a']], ['status' => 'cancelled', 'courier_phone' => 'abc']] as $bad) {
            $r = $this->api('PATCH', "/api/v1/admin/orders/{$no}/status", $this->admin, $bad);
            $r->assertStatus(422);
            $this->assertSame('VALIDATION_FAILED', $this->json($r)['error']['code']);
        }
        $this->api('PATCH', "/api/v1/admin/orders/{$no}/status", $this->admin, ['status' => 'cancelled', 'note' => str_repeat('ن', 900)])->assertStatus(200);
        $ev = \Config\Database::connect()->table('order_events')->where('event_type', 'status_changed')->orderBy('id', 'DESC')->get()->getRow();
        $this->assertLessThanOrEqual(500, mb_strlen((string) $ev->note));
    }

    public function testTerminalOrdersCannotBeReopened(): void
    {
        foreach (['cancelled', 'completed', 'expired'] as $terminal) {
            $no = $this->place(1);
            $this->setStatus($no, $terminal);
            $before = $this->stock();
            foreach (['confirmed', 'pending_payment', 'cancelled'] as $to) {
                $this->patch($no, $to)->assertStatus(409);
            }
            $this->assertSame($before, $this->stock(), "$terminal order must not restore stock again");
        }
    }

    public function testCancelRestoresStockExactlyOnce(): void
    {
        $no = $this->place(3);
        $this->assertSame(7, $this->stock());
        $this->patch($no, 'cancelled')->assertStatus(200);
        $this->assertSame(10, $this->stock());
        $this->patch($no, 'cancelled')->assertStatus(409);
        $this->assertSame(10, $this->stock());
    }

    /** R-04: the generic PATCH cannot confirm an order whose proof was never approved. */
    public function testPatchCannotConfirmWithoutApprovedProofAndCancelClosesPendingProof(): void
    {
        $no = $this->place(1);
        $db = \Config\Database::connect();
        $oid = (int) $db->table('orders')->where('order_number', $no)->get()->getRow()->id;
        $this->setStatus($no, 'payment_review');
        $db->table('payment_proofs')->insert(['order_id' => $oid, 'file_path' => 'uploads/proofs/none.jpg', 'status' => 'pending', 'created_at' => gmdate('Y-m-d H:i:s')]);
        $this->patch($no, 'confirmed')->assertStatus(409);
        $this->assertSame('payment_review', $db->table('orders')->where('id', $oid)->get()->getRow()->status);

        $this->patch($no, 'cancelled')->assertStatus(200);
        $this->assertSame('rejected', $db->table('payment_proofs')->where('order_id', $oid)->get()->getRow()->status);
        $this->assertSame(10, $this->stock());
    }

    /** R-05 */
    public function testReviewLeftUnansweredPastTheSlaIsCancelledAndStockReleased(): void
    {
        $no = $this->place(2);
        $db = \Config\Database::connect();
        $this->setStatus($no, 'payment_review');
        $db->table('orders')->where('order_number', $no)->update(['updated_at' => gmdate('Y-m-d H:i:s', time() - 100 * 3600)]);
        $this->assertSame(8, $this->stock());
        $this->assertGreaterThanOrEqual(1, (new \App\Services\OrderService())->expireStaleReviews());
        $closed = $db->table('orders')->where('order_number', $no)->get()->getRow();
        $this->assertSame('cancelled', $closed->status);
        $events = $db->table('order_events')->where('order_id', $closed->id)->where('to_status', 'cancelled')->get()->getResult();
        $this->assertCount(1, $events);
        $this->assertNull($events[0]->actor_user_id);
        $this->assertSame(10, $this->stock());

        $fresh = $this->place(1);
        $this->setStatus($fresh, 'payment_review');
        (new \App\Services\OrderService())->expireStaleReviews();
        $this->assertSame('payment_review', $db->table('orders')->where('order_number', $fresh)->get()->getRow()->status, 'inside the SLA: untouched');
    }

    public function testStaleReviewJobCannotCancelAnUpdatedOrApprovedOrder(): void
    {
        $no = $this->place(1);
        $service = new \App\Services\OrderService();
        $cutoff = gmdate('Y-m-d H:i:s', time() - 72 * 3600);
        foreach (['payment_review', 'confirmed'] as $status) {
            $this->setStatus($no, $status);
            try {
                $service->updateOrderStatus($no, 'cancelled', null, reviewCutoff: $cutoff);
                $this->fail('The selected review is no longer overdue');
            } catch (\App\Exceptions\ConflictException) {
                $row = \Config\Database::connect()->table('orders')->where('order_number', $no)->get()->getRow();
                $this->assertSame($status, $row->status);
                $this->assertSame(9, $this->stock());
            }
        }
    }

    public function testExpiredLockCannotBeExtendedOrRevived(): void
    {
        $no = $this->place(2);
        $this->expireLock($no);
        $res = $this->api('POST', "/api/v1/admin/orders/{$no}/lock", $this->admin, ['hours' => 24]);
        $res->assertStatus(409);
        $row = \Config\Database::connect()->table('orders')->where('order_number', $no)->get()->getRow();
        $this->assertSame('expired', $row->status);
        $this->assertSame(10, $this->stock(), 'lazy expiry released the reservation');
        $this->patch($no, 'confirmed')->assertStatus(409);
    }

    public function testProofUploadAfterLockExpiryIsRefused(): void
    {
        $no = $this->place(1);
        $this->expireLock($no);
        $uid = (int) \Config\Database::connect()->table('orders')->where('order_number', $no)->get()->getRow()->user_id;
        $f = tempnam(sys_get_temp_dir(), 'pf');
        file_put_contents($f, 'x');
        $this->expectException(\App\Exceptions\ConflictException::class);
        (new PaymentProofService())->uploadProof($no, $uid, new UploadedFile($f, 'r.jpg', 'image/jpeg', 1, UPLOAD_ERR_OK));
    }

    public function testLockStillOpenExtendsFromNow(): void
    {
        $no = $this->place(1);
        $db = \Config\Database::connect();
        $before = strtotime($db->table('orders')->where('order_number', $no)->get()->getRow()->lock_expires_at . ' UTC');
        $this->api('POST', "/api/v1/admin/orders/{$no}/lock", $this->admin, ['hours' => 5])->assertStatus(200);
        $after = strtotime($db->table('orders')->where('order_number', $no)->get()->getRow()->lock_expires_at . ' UTC');
        $this->assertGreaterThan($before + 4 * 3600, $after);
    }

    /** Price-lock: later rate/price edits never change an order already placed. */
    public function testPlacedOrderKeepsItsPricesWhenRateAndProductChange(): void
    {
        $s = new SettingService();
        $s->set('exchange_rate_sdg', '3000');
        $no = $this->place(1);
        $before = $this->json($this->api('GET', "/api/v1/orders/{$no}", $this->cust))['data'];
        $s->set('exchange_rate_sdg', '4500');
        \Config\Database::connect()->table('products')->where('id', self::PID)->update(['price_aed' => 99999]);
        $after = $this->json($this->api('GET', "/api/v1/orders/{$no}", $this->cust))['data'];
        $this->assertSame($before['total_sdg'], $after['total_sdg']);
        $this->assertSame($before['subtotal_sdg'], $after['subtotal_sdg']);
        $this->assertSame($before['items'][0]['unit_price_sdg'] ?? null, $after['items'][0]['unit_price_sdg'] ?? null);
    }

    protected function tearDown(): void
    {
        $db = \Config\Database::connect();
        $u = $db->table('users')->where('email', 'lock_cust@example.com')->get()->getRow();
        if ($u) {
            $ids = array_map(static fn ($r) => (int) $r['id'], $db->table('orders')->where('user_id', $u->id)->get()->getResultArray());
            if ($ids !== []) {
                foreach (['order_items', 'order_events', 'payment_proofs'] as $t) {
                    $db->table($t)->whereIn('order_id', $ids)->delete();
                }
                $db->table('orders')->whereIn('id', $ids)->delete();
            }
        }
        parent::tearDown();
    }
}
