<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\OpenOrders;
use Tests\Support\Concerns\ReviewFixtures;
use Tests\Support\Concerns\StoreFixtures;
use Tests\Support\Libraries\LeakScanner;

/**
 * Round C.2: the reference currency and the exchange rate never reach a customer (keys or words) through any
 * order endpoint or notification text, including text that staff type. The admin detail may carry them.
 *
 * @internal
 */
final class CustomerOrderLeakTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;
    use ReviewFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $admin = '';
    private string $cust  = '';
    private int $custId   = 0;

    protected function setUp(): void
    {
        parent::setUp();
        OpenOrders::close();
        $_FILES = [];
        $this->admin  = $this->tokenFor($this->staffUser('leak-admin@wex.sd', 'admin', 'مدير التسريب'));
        $c            = $this->makeUser('leak-cust@example.com');
        $this->custId = (int) $c->id;
        $this->cust   = $this->tokenFor($c);
        \Config\Database::connect()->table('products')->where('id', 1)->update(['stock_quantity' => 50, 'is_active' => 1]);
    }

    protected function tearDown(): void
    {
        $_FILES = [];
        parent::tearDown();
    }

    /** @param mixed $payload */
    private function assertClean(string $where, $payload): void
    {
        $this->assertSame([], LeakScanner::find($payload), "$where: reference-currency or rate key");
        array_walk_recursive($payload, function ($v, $k) use ($where): void {
            if (is_string($v)) {
                $this->assertDoesNotMatchRegularExpression('/\bAED\b|\bUSD\b|dirham|درهم|دراهم|دولار|سعر الصرف/iu', $v, "$where: reference-currency word under '$k'");
            }
        });
    }

    private function place(): string
    {
        $r = $this->api('POST', '/api/v1/orders', $this->cust, ['order_type' => 'pickup', 'contact_phone' => '0912345678', 'items' => [['product_id' => 1, 'quantity' => 1]]]);
        $r->assertStatus(201);
        $this->assertClean('create response', $this->json($r));

        return $this->json($r)['data']['order_number'];
    }

    private function upload(string $no)
    {
        $tmp = tempnam(sys_get_temp_dir(), 'leak_') . '.jpg';
        $img = imagecreatetruecolor(60, 60);
        imagejpeg($img, $tmp);
        imagedestroy($img);
        $files = ['proof_image' => ['name' => 'r.jpg', 'type' => 'image/jpeg', 'size' => filesize($tmp), 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK]];
        $_FILES = $files;
        service('superglobals')->setFilesArray($files);
        \Config\Services::resetSingle('request');

        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->cust])->post("/api/v1/orders/{$no}/payment-proof", ['sender_name' => 'عمر', 'reference_number' => 'MB-1']);
    }

    public function testCustomerOrderEndpointsCarryNoReferenceCurrencyOrRate(): void
    {
        $no = $this->place();

        $up = $this->upload($no);
        $up->assertStatus(201);
        $this->assertClean('proof upload', $this->json($up));
        $proofId = $this->json($up)['data']['proof_id'];

        $detail = $this->api('GET', "/api/v1/orders/$no", $this->cust);
        $detail->assertStatus(200);
        $this->assertClean('detail', $this->json($detail));

        $list = $this->api('GET', '/api/v1/orders', $this->cust);
        $list->assertStatus(200);
        $this->assertNotSame([], $this->json($list)['data']);
        $this->assertClean('list', $this->json($list));

        $this->api('POST', "/api/v1/admin/orders/$no/proofs/$proofId/review", $this->admin, ['action' => 'reject', 'reason_code' => 'amount_mismatch'])->assertStatus(200);
        $this->assertClean('detail after reject', $this->json($this->api('GET', "/api/v1/orders/$no", $this->cust)));

        $notes = $this->api('GET', '/api/v1/notifications?per_page=50', $this->cust);
        $notes->assertStatus(200);
        $items = $this->json($notes)['data'];
        $this->assertNotSame([], $items);
        $this->assertClean('notifications', $this->json($notes));

        $reorder = $this->api('POST', "/api/v1/orders/$no/reorder", $this->cust, []);
        $this->assertContains($reorder->response()->getStatusCode(), [200, 201, 409]);
        $this->assertClean('reorder', $this->json($reorder));

        $cancel = $this->api('POST', "/api/v1/orders/$no/cancel", $this->cust, []);
        $this->assertClean('cancel', $this->json($cancel));
    }

    public function testAdminDetailMayCarryThem(): void
    {
        $o = $this->reviewOrder($this->custId);
        $j = $this->json($this->api('GET', "/api/v1/admin/orders/{$o['no']}", $this->admin));
        $this->assertNotSame([], LeakScanner::find($j['data']), 'admin detail still shows the rate snapshot and AED subtotal');
        $this->assertArrayHasKey('rate_sdg_snapshot', $j['data']);
        $this->assertArrayHasKey('subtotal_aed', $j['data']);
    }

    /** Text staff type reaches the customer (timeline, proof note, notification), so it may not name the reference currency. */
    public function testStaffTextThatReachesTheCustomerIsScreened(): void
    {
        $o = $this->reviewOrder($this->custId);
        $url = "/api/v1/admin/orders/{$o['no']}/proofs/{$o['proof']}/review";
        foreach (['المبلغ بالدولار غير مطابق', 'الرصيد 500 AED فقط', 'حسب سعر الصرف اليوم', 'قيمة الدرهم'] as $text) {
            $r = $this->api('POST', $url, $this->admin, ['action' => 'reject', 'reason_code' => 'other', 'reason_text' => $text]);
            $r->assertStatus(422);
            $this->assertArrayHasKey('reason_text', $this->json($r)['error']['fields'], $text);
        }
        $r = $this->api('POST', $url, $this->admin, ['action' => 'approve', 'note' => 'تم التحويل 100 USD']);
        $r->assertStatus(422);
        $this->assertArrayHasKey('note', $this->json($r)['error']['fields']);

        $s = $this->api('PATCH', "/api/v1/admin/orders/{$o['no']}/status", $this->admin, ['status' => 'cancelled', 'note' => 'السعر بالدولار تغير']);
        $s->assertStatus(422);
        $this->assertArrayHasKey('note', $this->json($s)['error']['fields']);
        $s = $this->api('PATCH', "/api/v1/admin/orders/{$o['no']}/status", $this->admin, ['status' => 'cancelled', 'cancelled_reason' => 'dirham rate']);
        $s->assertStatus(422);
        $this->assertArrayHasKey('cancelled_reason', $this->json($s)['error']['fields']);

        $this->assertSame('payment_review', \Config\Database::connect()->table('orders')->where('id', $o['id'])->get()->getRow()->status, 'nothing was applied');
        $this->assertSame(0, $this->eventCount($o['id'], 'payment_rejected'));

        // plain staff text is fine
        $this->api('POST', $url, $this->admin, ['action' => 'reject', 'reason_code' => 'other', 'reason_text' => 'اسم المحول غير مطابق'])->assertStatus(200);
    }
}
