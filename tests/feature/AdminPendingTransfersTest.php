<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\ReviewFixtures;
use Tests\Support\Concerns\StoreFixtures;

/**
 * Round C.2: GET /admin/dashboard `pending_transfers` = orders waiting for a transfer review (bell and payments badge).
 *
 * @internal
 */
final class AdminPendingTransfersTest extends CIUnitTestCase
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
    private string $staff = '';
    private int $custId   = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin  = $this->tokenFor($this->staffUser('pt-admin@wex.sd', 'admin', 'مدير'));
        $this->staff  = $this->tokenFor($this->staffUser('pt-staff@wex.sd', 'staff', 'موظف'));
        $this->custId = (int) $this->makeUser('pt-cust@example.com')->id;
    }

    private function pending(?string $tok = null): int
    {
        $r = $this->api('GET', '/api/v1/admin/dashboard', $tok ?? $this->admin);
        $r->assertStatus(200);
        $d = $this->json($r)['data'];
        $this->assertArrayHasKey('pending_transfers', $d);
        $this->assertIsInt($d['pending_transfers']);

        return $d['pending_transfers'];
    }

    public function testCountsOnlyOrdersWaitingForReview(): void
    {
        $base = $this->pending();

        $a = $this->reviewOrder($this->custId);
        $b = $this->reviewOrder($this->custId);
        $this->assertSame($base + 2, $this->pending());

        // not waiting: awaiting upload, cancelled, confirmed, a rejected proof, a replaced proof
        $this->reviewOrder($this->custId, 'pending_payment', 'rejected');
        $this->reviewOrder($this->custId, 'cancelled', 'rejected');
        $this->reviewOrder($this->custId, 'confirmed', 'approved');
        $this->reviewOrder($this->custId, 'payment_review', 'replaced');
        $this->assertSame($base + 2, $this->pending());

        // an order with two pending rows still counts once
        \Config\Database::connect()->table('payment_proofs')->insert(['order_id' => $a['id'], 'file_path' => 'uploads/proofs/none2.jpg', 'status' => 'pending', 'created_at' => gmdate('Y-m-d H:i:s')]);
        $this->assertSame($base + 2, $this->pending());

        $this->api('POST', "/api/v1/admin/orders/{$b['no']}/proofs/{$b['proof']}/review", $this->admin, ['action' => 'reject', 'reason_code' => 'unclear_receipt'])->assertStatus(200);
        $this->assertSame($base + 1, $this->pending(), 'a reviewed order leaves the count');
    }

    public function testStaffSeeItAndCustomersDoNot(): void
    {
        $this->assertIsInt($this->pending($this->staff));
        $this->api('GET', '/api/v1/admin/dashboard', $this->tokenFor($this->makeUser('pt-cust@example.com')))->assertStatus(403);
    }

    public function testItIsOneCheapQuery(): void
    {
        $queries = [];
        Events::on('DBQuery', static function ($q) use (&$queries): void {
            $queries[] = (string) $q;
        });
        $this->pending();
        $hits = array_filter($queries, static fn (string $q) => (bool) preg_match("/`status` = 'payment_review'.*`id` IN \(SELECT `order_id` FROM `payment_proofs`/is", preg_replace('/\s+/', ' ', $q)));
        $this->assertCount(1, $hits, 'exactly one query computes pending_transfers');
    }
}
