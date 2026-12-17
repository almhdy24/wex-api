<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Services\AccountPurgeService;
use App\Services\SettingService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\Concerns\SeedsAccountFootprint;
use Tests\Support\Concerns\StoreFixtures;

/** @internal */
final class AccountPurgeTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use StoreFixtures;
    use SeedsAccountFootprint;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private AccountPurgeService $svc;
    private string $originalRetention;

    protected function tearDown(): void
    {
        (new SettingService())->set('order_retention_days', $this->originalRetention);
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = new AccountPurgeService();
        $this->originalRetention = (string) (new SettingService())->get('order_retention_days', AccountPurgeService::DEFAULT_RETENTION_DAYS);
        (new SettingService())->set('order_retention_days', '365');
    }

    private function victim(string $tag): array
    {
        $this->wipeFootprint("purge_{$tag}@example.com", $tag);
        $u = $this->makeUser("purge_{$tag}@example.com");

        return $this->seedFootprint($u, $tag);
    }

    public function testPurgeRemovesEverythingOfTheUserAndFiles(): void
    {
        $f = $this->victim('p1');
        $this->assertFileExists($f['proof_file']);
        $before = $this->footprintCounts($f);
        foreach ($before as $t => $n) {
            $this->assertGreaterThan(0, $n, "fixture should fill {$t}");
        }

        $this->assertTrue($this->svc->purgeUser($f['user_id']));

        foreach ($this->footprintCounts($f) as $t => $n) {
            $this->assertSame(0, $n, "{$t} must be empty after purge");
        }
        $this->assertFileDoesNotExist($f['proof_file']);

        $db   = \Config\Database::connect();
        $user = $db->table('users')->where('id', $f['user_id'])->get()->getRowArray();
        $this->assertNotNull($user, 'tombstone kept because anonymised orders still reference it');
        $this->assertNotSame($f['email'], $user['email']);
        $this->assertNull($user['phone']);
        $this->assertNull($user['google_id']);
        $this->assertNull($user['avatar_url']);
        $this->assertNotNull($user['purged_at']);
        $this->assertNotNull($user['deleted_at']);
    }

    public function testOrdersKeepOnlyAnonymisedAccountingRecord(): void
    {
        $f = $this->victim('p2');
        $this->svc->purgeUser($f['user_id']);
        $db = \Config\Database::connect();
        $o  = $db->table('orders')->where('id', $f['order_ids'][0])->get()->getRowArray();

        $this->assertSame('WX-P2', $o['order_number']);
        $this->assertSame(296000, (int) $o['total_sdg']);
        $this->assertSame(300000, (int) $o['subtotal_sdg']);
        $this->assertSame('completed', $o['status']);
        $this->assertNotNull($o['created_at']);
        $this->assertNotNull($o['anonymized_at']);
        $this->assertNull($o['delivery_address']);
        $this->assertSame('', (string) $o['delivery_phone']);
        $this->assertNull($o['customer_note']);
        $this->assertNull($o['courier_name']);
        $this->assertNull($o['courier_phone']);
        $this->assertNull($o['cancelled_reason']);
        $this->assertNull($o['idempotency_key']);
        $this->assertSame(1, (int) $db->table('order_items')->where('order_id', $o['id'])->countAllResults());
        $ev = $db->table('order_events')->where('order_id', $o['id'])->get()->getRowArray();
        $this->assertNull($ev['note']);
        $this->assertNull($ev['actor_user_id']);
    }

    public function testAuditLogsAnonymised(): void
    {
        $f = $this->victim('p3');
        $this->svc->purgeUser($f['user_id']);
        $db   = \Config\Database::connect();
        $rows = $db->table('audit_logs')->like('details', $f['email'])->countAllResults();
        $this->assertSame(0, $rows);
        $this->assertSame(0, $db->table('audit_logs')->where('user_id', $f['user_id'])->countAllResults());
    }

    public function testOtherUsersAreUntouched(): void
    {
        $a = $this->victim('p4a');
        $b = $this->victim('p4b');
        $beforeB = $this->footprintCounts($b);
        $this->svc->purgeUser($a['user_id']);

        $this->assertSame($beforeB, $this->footprintCounts($b));
        $this->assertFileExists($b['proof_file']);
        $db = \Config\Database::connect();
        $o  = $db->table('orders')->where('id', $b['order_ids'][0])->get()->getRowArray();
        $this->assertNotNull($o['delivery_address']);
        $this->assertNull($o['anonymized_at']);
        $u = $db->table('users')->where('id', $b['user_id'])->get()->getRowArray();
        $this->assertSame($b['email'], $u['email']);
        @unlink($b['proof_file']);
    }

    public function testPurgeIsIdempotent(): void
    {
        $f = $this->victim('p5');
        $this->assertTrue($this->svc->purgeUser($f['user_id']));
        $this->assertFalse($this->svc->purgeUser($f['user_id']), 'second run is a no-op');
        $this->assertSame(array_fill_keys(array_keys($this->footprintCounts($f)), 0), $this->footprintCounts($f));
    }

    public function testMissingProofFileDoesNotBlockPurge(): void
    {
        $f = $this->victim('p6');
        unlink($f['proof_file']);
        $this->assertTrue($this->svc->purgeUser($f['user_id']));
        $this->assertSame(0, $this->footprintCounts($f)['payment_proofs']);
    }

    public function testProofPathOutsideUploadsIsNeverUnlinked(): void
    {
        $f = $this->victim('p7');
        $outside = WRITEPATH . 'keep_me_p7.txt';
        file_put_contents($outside, 'x');
        \Config\Database::connect()->table('payment_proofs')->where('order_id', $f['order_ids'][0])->update(['file_path' => '../writable/keep_me_p7.txt']);
        $this->svc->purgeUser($f['user_id']);
        $this->assertFileExists($outside);
        @unlink($outside);
    }

    public function testPurgeDueRespectsGracePeriodAndChunks(): void
    {
        $due   = $this->victim('p8a');
        $later = $this->victim('p8b');
        $none  = $this->victim('p8c');
        $db    = \Config\Database::connect();
        $db->table('users')->where('id', $due['user_id'])->update(['deletion_requested_at' => gmdate('Y-m-d H:i:s', time() - 15 * 86400), 'deletion_scheduled_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
        $db->table('users')->where('id', $later['user_id'])->update(['deletion_requested_at' => gmdate('Y-m-d H:i:s'), 'deletion_scheduled_at' => gmdate('Y-m-d H:i:s', time() + 13 * 86400)]);

        $r = $this->svc->purgeDue(10);
        $this->assertGreaterThanOrEqual(1, $r['purged']);
        $this->assertSame(0, array_sum($this->footprintCounts($due)));
        $this->assertGreaterThan(0, array_sum($this->footprintCounts($later)), 'inside grace period: untouched');
        $this->assertGreaterThan(0, array_sum($this->footprintCounts($none)), 'never requested: untouched');

        $again = $this->svc->purgeDue(10);
        $this->assertSame(0, $again['purged'], 'idempotent');
        @unlink($later['proof_file']);
        @unlink($none['proof_file']);
    }

    public function testRetentionReducesOldAnonymisedOrdersToTotals(): void
    {
        $f = $this->victim('p9');
        $this->svc->purgeUser($f['user_id']);
        $db = \Config\Database::connect();
        $oid = $f['order_ids'][0];

        $this->svc->reduceExpiredOrders(100);
        $this->assertSame(1, (int) $db->table('order_items')->where('order_id', $oid)->countAllResults(), 'inside retention: items stay');

        $db->table('orders')->where('id', $oid)->update(['created_at' => gmdate('Y-m-d H:i:s', time() - 400 * 86400)]);
        $this->assertGreaterThanOrEqual(1, $this->svc->reduceExpiredOrders(100));
        $o = $db->table('orders')->where('id', $oid)->get()->getRowArray();
        $this->assertSame(296000, (int) $o['total_sdg']);
        $this->assertNotNull($o['totals_only_at']);
        $this->assertSame(0, (int) $db->table('order_items')->where('order_id', $oid)->countAllResults());
        $this->assertSame(0, (int) $db->table('order_events')->where('order_id', $oid)->countAllResults());
        $this->assertSame(0, $this->svc->reduceExpiredOrders(100), 'idempotent');
    }

    private function setOrderStatus(array $f, string $status): void
    {
        \Config\Database::connect()->table('orders')->whereIn('id', $f['order_ids'])->update(['status' => $status]);
    }

    /** R-03: an order being fulfilled keeps its address and phone; the purge waits. */
    public function testPurgeIsDeferredWhileAnOrderIsBeingFulfilled(): void
    {
        foreach (['confirmed', 'ready_for_pickup', 'out_for_delivery'] as $i => $st) {
            $f = $this->victim('d' . $i);
            $this->setOrderStatus($f, $st);
            $this->assertFalse($this->svc->purgeUser($f['user_id']), $st);
            $o = \Config\Database::connect()->table('orders')->where('id', $f['order_ids'][0])->get()->getRowArray();
            $this->assertNotSame('', $o['delivery_phone']);
            $this->assertNull($o['anonymized_at']);
            $this->assertFileExists($f['proof_file']);
            $this->setOrderStatus($f, 'completed');
            $this->assertTrue($this->svc->purgeUser($f['user_id']), 'purges once the order is finished');
        }
    }

    /** R-03/R-04: unpaid orders are cancelled properly: stock back, coupon released, proof closed. */
    public function testUnpaidOrdersAreCancelledWithStockRestored(): void
    {
        foreach (['pending_payment', 'payment_review'] as $i => $st) {
            $f = $this->victim('c' . $i);
            $db = \Config\Database::connect();
            $pid = (int) $db->table('order_items')->where('order_id', $f['order_ids'][0])->get()->getRow()->product_id;
            $this->setOrderStatus($f, $st);
            $stock = (int) $db->table('products')->where('id', $pid)->get()->getRow()->stock_quantity;
            $this->assertTrue($this->svc->purgeUser($f['user_id']));
            $this->assertSame($stock + 1, (int) $db->table('products')->where('id', $pid)->get()->getRow()->stock_quantity, "$st stock restored");
            $this->assertContains($db->table('orders')->where('id', $f['order_ids'][0])->get()->getRow()->status, ['cancelled', 'expired'], 'closed either way (lock may lapse first)');
        }
    }

    /** R-03: retention reduction never touches orders that were not finished. */
    public function testReduceOnlyTouchesFinishedOrders(): void
    {
        $f = $this->victim('r1');
        $this->svc->purgeUser($f['user_id']);
        $db = \Config\Database::connect();
        $db->table('orders')->where('id', $f['order_ids'][0])->update(['status' => 'confirmed', 'created_at' => gmdate('Y-m-d H:i:s', time() - 900 * 86400)]);
        $this->svc->reduceExpiredOrders(100);
        $this->assertNull($db->table('orders')->where('id', $f['order_ids'][0])->get()->getRow()->totals_only_at);
        $this->assertSame(1, $db->table('order_items')->where('order_id', $f['order_ids'][0])->countAllResults());
    }

    public function testUserWithoutOrdersIsRemovedCompletely(): void
    {
        $this->wipeFootprint('purge_noorders@example.com', 'none');
        $u = $this->makeUser('purge_noorders@example.com');
        $this->assertTrue($this->svc->purgeUser((int) $u->id));
        $this->assertNull(\Config\Database::connect()->table('users')->where('id', $u->id)->get()->getRowArray());
    }

    public function testMailLogFilesForTheEmailAreRemoved(): void
    {
        $f   = $this->victim('p10');
        $dir = WRITEPATH . 'logs/emails';
        @mkdir($dir, 0775, true);
        $mine   = $dir . '/email_test_p10_mine.log';
        $others = $dir . '/email_test_p10_other.log';
        file_put_contents($mine, "=== LOG ===\nTo: {$f['email']}\nSubject: x\n");
        file_put_contents($others, "=== LOG ===\nTo: someone_else@example.com\nSubject: x\n");
        $this->svc->purgeUser($f['user_id']);
        $this->assertFileDoesNotExist($mine);
        $this->assertFileExists($others);
        @unlink($others);
    }
}
