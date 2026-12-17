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
 * Phase 1.11: GET /admin/orders cursor, total, date/name/lock/sla/coupon filters, query count.
 *
 * @internal
 */
final class AdminOrdersListTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $admin;
    /** @var array<string,int> */
    private array $ids = [];
    private int $queries = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Events::on('DBQuery', function (): void {
            $this->queries++;
        });
        $this->admin = $this->tokenFor($this->makeUser('admin@wextechnology.com', 'admin'));
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        parent::tearDown();
    }

    private function cleanup(): void
    {
        $db  = \Config\Database::connect();
        $oid = array_map(static fn ($r) => (int) $r['id'], $db->table('orders')->like('order_number', 'ZT-', 'after')->get()->getResultArray());
        if ($oid !== []) {
            $db->table('payment_proofs')->whereIn('order_id', $oid)->delete();
            $db->table('orders')->whereIn('id', $oid)->delete();
        }
        $db->table('users')->like('email', 'zt_', 'after')->delete();
    }

    private function order(string $no, int $userId, array $over = []): int
    {
        $db = \Config\Database::connect();
        $db->table('orders')->insert($over + [
            'order_number' => $no, 'user_id' => $userId, 'status' => 'pending_payment', 'delivery_type' => 'pickup',
            'delivery_phone' => '0911000000', 'rate_sdg_snapshot' => 3000, 'subtotal_aed' => 10, 'subtotal_sdg' => 30000,
            'total_sdg' => 30000, 'lock_expires_at' => gmdate('Y-m-d H:i:s', time() + 7200),
            'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return $this->ids[$no] = (int) $db->insertID();
    }

    private function proof(int $orderId, string $createdAt): void
    {
        \Config\Database::connect()->table('payment_proofs')->insert([
            'order_id' => $orderId, 'file_path' => 'x/y.jpg', 'status' => 'pending', 'created_at' => $createdAt,
        ]);
    }

    /** @return list<string> */
    private function numbers(string $qs): array
    {
        $res = $this->api('GET', '/api/v1/admin/orders?' . $qs, $this->admin);
        $res->assertStatus(200);

        return array_values(array_filter(array_column($this->json($res)['data'], 'order_number'), static fn ($n) => str_starts_with((string) $n, 'ZT-')));
    }

    public function testOldestReviewComesFirstBeforePagination(): void
    {
        $u = (int) $this->makeUser('zt_review@example.com')->id;
        foreach (['ZT-REVIEW1', 'ZT-REVIEW2'] as $no) {
            $this->order($no, $u, ['status' => 'payment_review']);
        }
        $qs = 'q=ZT-REVIEW&per_page=1&status=payment_review';
        $this->assertSame(['ZT-REVIEW1'], $this->numbers($qs . '&sort=oldest'));
        $this->assertSame(['ZT-REVIEW2'], $this->numbers($qs));
    }

    public function testKhartoumDayFilterConvertsToUtc(): void
    {
        $u = (int) $this->makeUser('zt_a@example.com')->id;
        // 22:30 UTC on 10 March is 00:30 on 11 March in Khartoum (UTC+2)
        $this->order('ZT-D1', $u, ['created_at' => '2026-03-10 22:30:00']);
        $this->assertSame(['ZT-D1'], $this->numbers('date_from=2026-03-11&date_to=2026-03-11&per_page=50'));
        $this->assertSame([], $this->numbers('date_from=2026-03-10&date_to=2026-03-10&per_page=50'));
        $this->api('GET', '/api/v1/admin/orders?date_from=nope', $this->admin)->assertStatus(422);
        $this->api('GET', '/api/v1/admin/orders?date_from=2026-03-12&date_to=2026-03-11', $this->admin)->assertStatus(422);
    }

    public function testNameSearchIsArabicNormalised(): void
    {
        $m = new \App\Models\UserModel();
        $m->insert(new \App\Entities\User(['name' => 'أحمد المَهدي', 'email' => 'zt_n@example.com', 'role' => 'customer', 'is_active' => true]));
        $u = (int) $m->where('email', 'zt_n@example.com')->first()->id;
        $this->order('ZT-N1', $u, ['delivery_phone' => '0922333444']);
        $this->assertSame(['ZT-N1'], $this->numbers('q=' . urlencode('احمد المهدى') . '&per_page=50'));
        $this->assertSame(['ZT-N1'], $this->numbers('q=ZT-N1'));
        $this->assertSame(['ZT-N1'], $this->numbers('q=0922333'));
        $this->assertSame([], $this->numbers('q=' . urlencode('غير موجود تماما')));
    }

    public function testLockSlaAndCouponFilters(): void
    {
        $u = (int) $this->makeUser('zt_l@example.com')->id;
        $soon = $this->order('ZT-L1', $u, ['lock_expires_at' => gmdate('Y-m-d H:i:s', time() + 1800)]);
        $this->order('ZT-L2', $u, ['lock_expires_at' => gmdate('Y-m-d H:i:s', time() + 36000)]);
        $before = rawurlencode(gmdate('Y-m-d\TH:i:s\Z', time() + 3600));
        $this->assertSame(['ZT-L1'], $this->numbers("lock_before={$before}&per_page=50"));

        $old = $this->order('ZT-S1', $u, ['status' => 'payment_review']);
        $this->proof($old, gmdate('Y-m-d H:i:s', time() - 10 * 3600));
        $this->proof($old, gmdate('Y-m-d H:i:s', time() - 9 * 3600));
        $new = $this->order('ZT-S2', $u, ['status' => 'payment_review']);
        $this->proof($new, gmdate('Y-m-d H:i:s', time() - 3600));
        $this->proof($new, gmdate('Y-m-d H:i:s', time() - 20 * 3600)); // latest proof is 1 h old
        $this->assertSame(['ZT-S1'], $this->numbers('sla_hours=8&per_page=50'));
        $this->api('GET', '/api/v1/admin/orders?sla_hours=0', $this->admin)->assertStatus(422);

        $c = \Config\Database::connect();
        $c->table('orders')->where('id', $soon)->update(['coupon_id' => 1, 'coupon_code' => 'ZT']);
        $this->assertSame(['ZT-L1'], $this->numbers('has_coupon=1&per_page=50'));
        $this->assertNotContains('ZT-L1', $this->numbers('has_coupon=0&per_page=50'));
    }

    public function testCursorWalkTotalAndLegacyPaging(): void
    {
        $u = (int) $this->makeUser('zt_c@example.com')->id;
        foreach (['ZT-C1', 'ZT-C2', 'ZT-C3', 'ZT-C4', 'ZT-C5'] as $n) {
            $this->order($n, $u);
        }
        $seen = [];
        $cursor = null;
        $pages = 0;
        do {
            $qs = 'limit=2&q=ZT-C' . ($cursor ? '&cursor=' . urlencode($cursor) : '');
            $body = $this->json($this->api('GET', '/api/v1/admin/orders?' . $qs, $this->admin));
            $this->assertSame(5, $body['meta']['total']);
            foreach ($body['data'] as $o) {
                $seen[] = $o['order_number'];
                $this->assertArrayHasKey('lock_expires_at', $o);
                $this->assertArrayHasKey('proofs', $o);
            }
            $cursor = $body['meta']['next_cursor'];
            $this->assertSame($cursor !== null, $body['meta']['has_more']);
        } while ($cursor !== null && ++$pages < 10);
        $this->assertSame(['ZT-C5', 'ZT-C4', 'ZT-C3', 'ZT-C2', 'ZT-C1'], $seen);

        // a cursor made for other filters is refused
        $first = $this->json($this->api('GET', '/api/v1/admin/orders?limit=2&q=ZT-C', $this->admin));
        $res = $this->api('GET', '/api/v1/admin/orders?limit=2&q=ZT-X&cursor=' . urlencode($first['meta']['next_cursor']), $this->admin);
        $res->assertStatus(422);
        $this->assertArrayHasKey('cursor', $this->json($res)['error']['fields']);
        $this->api('GET', '/api/v1/admin/orders?limit=2&cursor=garbage', $this->admin)->assertStatus(422);

        $legacy = $this->json($this->api('GET', '/api/v1/admin/orders?q=ZT-C&per_page=2&page=2', $this->admin));
        $this->assertSame(5, $legacy['meta']['total']);
        $this->assertSame(['ZT-C3', 'ZT-C2'], array_column($legacy['data'], 'order_number'));
        $this->assertSame(3, $legacy['meta']['total_pages']);
    }

    public function testStaffMayListAndQueryCountIsConstantWithFilters(): void
    {
        $staff = $this->tokenFor($this->makeUser('zt_staff@example.com', 'staff'));
        $u = (int) $this->makeUser('zt_q@example.com')->id;
        $qs = 'limit=50&q=ZT-Q&sla_hours=1&has_coupon=0&date_from=2020-01-01';
        $measure = function () use ($staff, $qs): int {
            $this->api('GET', '/api/v1/admin/orders?' . $qs, $staff)->assertStatus(200);
            $this->queries = 0;
            $this->api('GET', '/api/v1/admin/orders?' . $qs, $staff)->assertStatus(200);

            return $this->queries;
        };
        $o = $this->order('ZT-Q1', $u, ['status' => 'payment_review']);
        $this->proof($o, gmdate('Y-m-d H:i:s', time() - 5 * 3600));
        $small = $measure();
        for ($i = 2; $i < 9; $i++) {
            $o = $this->order('ZT-Q' . $i, $u, ['status' => 'payment_review']);
            $this->proof($o, gmdate('Y-m-d H:i:s', time() - 5 * 3600));
        }
        $this->assertSame($small, $measure());
        $this->assertCount(8, $this->numbers($qs));
    }
}
