<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\OpenOrders;
use Tests\Support\Concerns\StoreFixtures;

/**
 * Receipt upload honours Idempotency-Key: a retry with the same key replays the first result and creates
 * no second proof, file, timeline event or notification.
 *
 * @internal
 */
final class PaymentProofIdempotencyTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $cust  = '';
    private string $other = '';

    protected function setUp(): void
    {
        parent::setUp();
        OpenOrders::close();
        $_FILES = [];
        $this->cust  = $this->tokenFor($this->makeUser('pidem-cust@example.com'));
        $this->other = $this->tokenFor($this->makeUser('pidem-other@example.com'));
        $this->db->table('admin_idempotency_keys')->where('id >', 0)->delete();
        $this->db->table('products')->where('id', 1)->update(['stock_quantity' => 50, 'is_active' => 1]);
    }

    protected function tearDown(): void
    {
        $_FILES = [];
        parent::tearDown();
    }

    private function place(): string
    {
        $r = $this->withHeaders(['Authorization' => 'Bearer ' . $this->cust])
            ->withBody(json_encode(['order_type' => 'pickup', 'contact_phone' => '0912345678', 'items' => [['product_id' => 1, 'quantity' => 1]]]), 'application/json')
            ->post('/api/v1/orders');
        $r->assertStatus(201);

        return json_decode($r->getJSON(), true)['data']['order_number'];
    }

    private function upload(string $no, string $token, ?string $key, int $size = 60, bool $badFile = false)
    {
        $tmp = tempnam(sys_get_temp_dir(), 'pidem_') . '.jpg';
        if ($badFile) {
            file_put_contents($tmp, 'not an image at all');
        } else {
            $img = imagecreatetruecolor($size, $size);
            imagejpeg($img, $tmp);
            imagedestroy($img);
        }
        $files = ['proof_image' => ['name' => 'r.jpg', 'type' => 'image/jpeg', 'size' => filesize($tmp), 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK]];
        $_FILES = $files;
        service('superglobals')->setFilesArray($files);
        \Config\Services::resetSingle('request');
        \Config\Services::resetSingle('response');
        $h = ['Authorization' => 'Bearer ' . $token];
        if ($key !== null) {
            $h['Idempotency-Key'] = $key;
        }

        return $this->withHeaders($h)->post("/api/v1/orders/{$no}/payment-proof", ['sender_name' => 'عمر', 'reference_number' => 'MB-1']);
    }

    private function counts(string $no): array
    {
        $o = $this->db->table('orders')->where('order_number', $no)->get()->getRowArray();
        $id = (int) $o['id'];

        return [
            'proofs'  => $this->db->table('payment_proofs')->where('order_id', $id)->countAllResults(),
            'events'  => $this->db->table('order_events')->where('order_id', $id)->countAllResults(),
            'notifs'  => $this->db->table('notifications')->where('order_id', $id)->countAllResults(),
            'files'   => $this->fileCount($id),
        ];
    }

    private function fileCount(int $orderId): int
    {
        $row = $this->db->table('payment_proofs')->where('order_id', $orderId)->get()->getRowArray();
        if (!$row) {
            return 0;
        }
        $dir = WRITEPATH . ltrim(dirname((string) $row['file_path']), '/');

        return count(glob($dir . '/*') ?: []);
    }

    public function testSameKeyTwiceReplaysFirstResultWithNoSecondArtifacts(): void
    {
        $no = $this->place();
        $a  = $this->upload($no, $this->cust, 'rcpt-key:1.abcdef');
        $a->assertStatus(201);
        $after1 = $this->counts($no);
        $this->assertSame(1, $after1['proofs']);

        $b = $this->upload($no, $this->cust, 'rcpt-key:1.abcdef');
        $b->assertStatus(201);
        $b->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame(json_decode($a->getJSON(), true)['data'], json_decode($b->getJSON(), true)['data']);
        $this->assertSame($after1, $this->counts($no));
    }

    public function testSameKeyDifferentFileIsKeyReused(): void
    {
        $no = $this->place();
        $this->upload($no, $this->cust, 'rcpt-key-2-abcdef', 60)->assertStatus(201);
        $r = $this->upload($no, $this->cust, 'rcpt-key-2-abcdef', 90);
        $r->assertStatus(409);
        $this->assertSame('IDEMPOTENCY_KEY_REUSED', json_decode($r->getJSON(), true)['error']['code']);
        $this->assertSame(1, $this->counts($no)['proofs']);
    }

    public function testNoHeaderBehavesAsBefore(): void
    {
        $no = $this->place();
        $this->upload($no, $this->cust, null, 60)->assertStatus(201);
        $r = $this->upload($no, $this->cust, null, 70);
        $r->assertStatus(201);
        $this->assertSame(2, $this->counts($no)['proofs']);
        $this->assertSame(0, $this->db->table('admin_idempotency_keys')->countAllResults());
    }

    public function testAnotherUsersKeyCannotReplay(): void
    {
        $no = $this->place();
        $this->upload($no, $this->cust, 'rcpt-key-3-abcdef')->assertStatus(201);
        $r = $this->upload($no, $this->other, 'rcpt-key-3-abcdef');
        $r->assertStatus(404);
        $this->assertNull($r->response()->getHeaderLine('Idempotent-Replayed') ?: null);
        $this->assertSame(1, $this->counts($no)['proofs']);
    }

    public function testFailedValidationDoesNotBurnTheKey(): void
    {
        $no = $this->place();
        $bad = $this->upload($no, $this->cust, 'rcpt-key-4-abcdef', 60, true);
        $this->assertSame(422, $bad->response()->getStatusCode());
        $this->assertSame(0, $this->counts($no)['proofs']);
        $this->assertSame(0, $this->db->table('admin_idempotency_keys')->countAllResults());

        $ok = $this->upload($no, $this->cust, 'rcpt-key-4-abcdef', 60);
        $ok->assertStatus(201);
        $this->assertSame('', $ok->response()->getHeaderLine('Idempotent-Replayed'));
    }

    public function testOverlongOrInvalidKeyIs422(): void
    {
        $no = $this->place();
        $this->upload($no, $this->cust, str_repeat('a', 121))->assertStatus(422);
        $this->upload($no, $this->cust, 'bad key with spaces!')->assertStatus(422);
        $this->assertSame(0, $this->counts($no)['proofs']);
        $this->upload($no, $this->cust, str_repeat('a', 120))->assertStatus(201);
    }
}
