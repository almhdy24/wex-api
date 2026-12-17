<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/**
 * Phase 1.11: GET /admin/alerts (demand per product, no PII) and GET /admin/customers (cursor, read-only).
 *
 * @internal
 */
final class AdminAlertsCustomersTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private int $queries = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Events::on('DBQuery', function (): void {
            $this->queries++;
        });
        $this->cleanup();
        \Config\Database::connect()->transBegin();
    }

    protected function tearDown(): void
    {
        \Config\Database::connect()->transRollback();
        $this->cleanup();
        parent::tearDown();
    }

    private function cleanup(): void
    {
        $db = \Config\Database::connect();
        $uids = array_map(static fn ($r) => (int) $r['id'], $db->table('users')->like('email', 'ac_', 'after')->get()->getResultArray());
        if ($uids !== []) {
            $db->table('product_alerts')->whereIn('user_id', $uids)->delete();
            $db->table('orders')->whereIn('user_id', $uids)->delete();
        }
        $db->table('users')->like('email', 'ac_', 'after')->delete();
    }

    private function alert(int $user, int $product, string $type, string $at, ?string $notified = null): void
    {
        \Config\Database::connect()->table('product_alerts')->insert([
            'user_id' => $user, 'product_id' => $product, 'type' => $type, 'created_at' => $at, 'notified_at' => $notified,
        ]);
    }

    public function testAlertsDemandPerProductWithoutPii(): void
    {
        $staff = $this->tokenFor($this->makeUser('ac_staff@example.com', 'staff'));
        $a = (int) $this->makeUser('ac_a@example.com')->id;
        $b = (int) $this->makeUser('ac_b@example.com')->id;
        $c = (int) $this->makeUser('ac_c@example.com')->id;
        $db = \Config\Database::connect();
        $db->table('product_alerts')->where('product_id', 1)->delete();
        $this->alert($a, 1, 'back_in_stock', '2026-01-02 10:00:00');
        $this->alert($b, 1, 'back_in_stock', '2026-01-01 10:00:00');
        $this->alert($c, 1, 'back_in_stock', '2026-01-03 10:00:00', '2026-01-04 00:00:00'); // already notified: not waiting
        $this->alert($a, 1, 'price_drop', '2026-01-05 10:00:00');

        $res  = $this->api('GET', '/api/v1/admin/alerts?type=back_in_stock&limit=50', $staff);
        $res->assertStatus(200);
        $body = $this->json($res);
        $row  = array_values(array_filter($body['data'], static fn ($r) => $r['product_id'] === 1))[0];
        $this->assertSame('back_in_stock', $row['type']);
        $this->assertSame(2, $row['waiting_count']);
        $this->assertSame('2026-01-01T10:00:00Z', $row['oldest_at']);
        $this->assertNotEmpty($row['product_name']);
        $this->assertArrayNotHasKey('user_id', $row);
        $this->assertArrayNotHasKey('email', $row);
        $raw = $res->getJSON();
        $this->assertStringNotContainsString('ac_a@example.com', $raw);
        $this->assertArrayHasKey('has_more', $body['meta']);

        $all = $this->json($this->api('GET', '/api/v1/admin/alerts?limit=50', $staff))['data'];
        $types = array_column(array_filter($all, static fn ($r) => $r['product_id'] === 1), 'type');
        sort($types);
        $this->assertSame(['back_in_stock', 'price_drop'], $types);

        $this->api('GET', '/api/v1/admin/alerts?type=bogus', $staff)->assertStatus(422);
        $this->api('GET', '/api/v1/admin/alerts')->assertStatus(401);
        $this->api('GET', '/api/v1/admin/alerts', $this->tokenFor($this->makeUser('ac_cust@example.com')))->assertStatus(403);
    }

    public function testAlertsCursorWalksProductsWithoutSplittingGroups(): void
    {
        $staff = $this->tokenFor($this->makeUser('ac_staff@example.com', 'staff'));
        $u = (int) $this->makeUser('ac_a@example.com')->id;
        $ids = array_map(static fn ($r) => (int) $r['id'], \Config\Database::connect()->table('products')->select('id')->orderBy('id', 'ASC')->limit(4)->get()->getResultArray());
        foreach ($ids as $pid) {
            $this->alert($u, $pid, 'back_in_stock', '2026-02-01 00:00:00');
            $this->alert($u, $pid, 'price_drop', '2026-02-01 00:00:00');
        }
        $seen = [];
        $cursor = null;
        $n = 0;
        do {
            $body = $this->json($this->api('GET', '/api/v1/admin/alerts?limit=2' . ($cursor ? '&cursor=' . urlencode($cursor) : ''), $staff));
            foreach ($body['data'] as $r) {
                $seen[] = $r['product_id'] . ':' . $r['type'];
            }
            $cursor = $body['meta']['next_cursor'];
        } while ($cursor !== null && ++$n < 20);
        $mine = array_values(array_filter($seen, static fn ($s) => in_array((int) explode(':', $s)[0], $ids, true)));
        $this->assertCount(8, $mine);
        $this->assertSame(count($seen), count(array_unique($seen)));
    }

    public function testCustomersListShape(): void
    {
        $staff = $this->tokenFor($this->makeUser('ac_staff@example.com', 'staff'));
        $m = new \App\Models\UserModel();
        $m->insert(new \App\Entities\User(['name' => 'إبراهيم الطيب', 'email' => 'ac_cust1@example.com', 'phone' => '0911222333', 'role' => 'customer', 'is_active' => true]));
        $u1 = (int) $m->where('email', 'ac_cust1@example.com')->first()->id;
        $u2 = (int) $this->makeUser('ac_cust2@example.com')->id;
        $db = \Config\Database::connect();
        foreach ([['ACO-1', '2026-03-01 10:00:00'], ['ACO-2', '2026-03-05 10:00:00']] as [$no, $at]) {
            $db->table('orders')->insert([
                'order_number' => $no, 'user_id' => $u1, 'status' => 'completed', 'delivery_type' => 'pickup', 'delivery_phone' => '0911',
                'rate_sdg_snapshot' => 3000, 'subtotal_aed' => 1, 'subtotal_sdg' => 1, 'total_sdg' => 1,
                'lock_expires_at' => $at, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }
        // a purged tombstone is never listed
        $m->insert(new \App\Entities\User(['name' => 'محذوف', 'email' => 'ac_gone@example.com', 'role' => 'customer', 'is_active' => false]));
        $db->table('users')->where('email', 'ac_gone@example.com')->update(['purged_at' => '2026-03-01 00:00:00']);

        $res = $this->api('GET', '/api/v1/admin/customers?q=' . urlencode('ابراهيم الطيب') . '&limit=20', $staff);
        $res->assertStatus(200);
        $body = $this->json($res);
        $this->assertCount(1, $body['data']);
        $r = $body['data'][0];
        $this->assertSame($u1, $r['id']);
        $this->assertSame(2, $r['orders_count']);
        $this->assertSame('2026-03-05T10:00:00Z', $r['last_order_at']);
        $this->assertTrue($r['is_active']);
        $this->assertSame(['id', 'name', 'email', 'phone', 'orders_count', 'last_order_at', 'is_active', 'created_at'], array_keys($r));
        $this->assertSame(1, $body['meta']['total']);

        $byEmail = $this->json($this->api('GET', '/api/v1/admin/customers?q=ac_cust2', $staff))['data'];
        $this->assertSame([$u2], array_column($byEmail, 'id'));
        $this->assertNull($byEmail[0]['last_order_at']);
        $this->assertSame(0, $byEmail[0]['orders_count']);

        $all = $this->json($this->api('GET', '/api/v1/admin/customers?q=ac_&limit=50', $staff))['data'];
        $this->assertNotContains('ac_gone@example.com', array_column($all, 'email'));
        $this->assertNotContains('ac_staff@example.com', array_column($all, 'email'), 'staff accounts are not customers');

        $this->api('POST', '/api/v1/admin/customers', $staff, [])->assertStatus(404);
        $this->api('GET', '/api/v1/admin/customers', $this->tokenFor($this->makeUser('ac_cust2@example.com')))->assertStatus(403);
    }

    public function testCustomersCursorAndQueryCount(): void
    {
        $staff = $this->tokenFor($this->makeUser('ac_staff@example.com', 'staff'));
        for ($i = 0; $i < 5; $i++) {
            $this->makeUser("ac_p{$i}@example.com");
        }
        $seen = [];
        $cursor = null;
        $n = 0;
        do {
            $body = $this->json($this->api('GET', '/api/v1/admin/customers?q=ac_p&limit=2' . ($cursor ? '&cursor=' . urlencode($cursor) : ''), $staff));
            $seen = array_merge($seen, array_column($body['data'], 'email'));
            $cursor = $body['meta']['next_cursor'];
        } while ($cursor !== null && ++$n < 10);
        $this->assertCount(5, array_unique($seen));
        $this->api('GET', '/api/v1/admin/customers?cursor=junk', $staff)->assertStatus(422);

        $measure = function () use ($staff): int {
            $this->api('GET', '/api/v1/admin/customers?limit=50', $staff)->assertStatus(200);
            $this->queries = 0;
            $this->api('GET', '/api/v1/admin/customers?limit=50', $staff)->assertStatus(200);

            return $this->queries;
        };
        $small = $measure();
        for ($i = 5; $i < 12; $i++) {
            $this->makeUser("ac_p{$i}@example.com");
        }
        $this->assertSame($small, $measure());
    }
}
