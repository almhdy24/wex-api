<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Services\NotificationService;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/**
 * Phase 1.6 N+1 guard: a list endpoint must issue the SAME number of SQL queries for 2 rows and for 10 rows.
 * Each case measures a small page, grows the data, measures again and requires equality.
 *
 * @internal
 */
final class QueryCountTest extends CIUnitTestCase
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
    }

    protected function tearDown(): void
    {
        // keep the shared testing DB clean for other suites
        $db = \Config\Database::connect();
        $db->table('products')->like('slug', 'qc-', 'after')->delete();
        $uid = $db->table('users')->like('email', 'qc_', 'after')->get()->getResultArray();
        $ids = array_map(static fn ($r) => (int) $r['id'], $uid);
        if ($ids !== []) {
            $oid = array_map(static fn ($r) => (int) $r['id'], $db->table('orders')->whereIn('user_id', $ids)->get()->getResultArray());
            if ($oid !== []) {
                foreach (['order_items', 'order_events', 'payment_proofs'] as $t) {
                    $db->table($t)->whereIn('order_id', $oid)->delete();
                }
                $db->table('orders')->whereIn('id', $oid)->delete();
            }
            foreach (['notifications', 'wishlist_items'] as $t) {
                $db->table($t)->whereIn('user_id', $ids)->delete();
            }
        }
        parent::tearDown();
    }

    private function queriesFor(string $path, ?string $token): int
    {
        $this->api('GET', $path, $token)->assertStatus(200); // warm-up: schema/settings/cache queries
        $this->queries = 0;
        $this->api('GET', $path, $token)->assertStatus(200);

        return $this->queries;
    }

    private function product(int $i): int
    {
        $db = \Config\Database::connect();
        $row = $db->table('products')->where('id', 1)->get()->getRowArray();
        unset($row['id']);
        $row['slug'] = 'qc-' . $i . '-' . bin2hex(random_bytes(3));
        $row['sku']  = null;
        $row['name'] = 'QC ' . $i;
        $db->table('products')->insert($row);

        return (int) $db->insertID();
    }

    public function testProductsListQueryCountIsConstant(): void
    {
        $small = $this->queriesFor('/api/v1/products?limit=2', null);
        $big   = $this->queriesFor('/api/v1/products?limit=24', null);
        $this->assertSame($small, $big, 'GET /products issues per-row queries');
    }

    public function testNotificationsListQueryCountIsConstant(): void
    {
        $u = $this->makeUser('qc_notif@example.com');
        $t = $this->tokenFor($u);
        $svc = new NotificationService();
        \Config\Database::connect()->table('notifications')->where('user_id', $u->id)->delete();
        for ($i = 0; $i < 2; $i++) {
            $svc->notify((int) $u->id, 'announcement', 'n' . $i, 'b', null, null, [], ['skip_push' => true]);
        }
        $small = $this->queriesFor('/api/v1/notifications?per_page=50', $t);
        for ($i = 0; $i < 8; $i++) {
            $svc->notify((int) $u->id, 'announcement', 'm' . $i, 'b', null, null, [], ['skip_push' => true]);
        }
        $this->assertSame($small, $this->queriesFor('/api/v1/notifications?per_page=50', $t));
    }

    public function testWishlistQueryCountIsConstant(): void
    {
        $u = $this->makeUser('qc_wish@example.com');
        $t = $this->tokenFor($u);
        $db = \Config\Database::connect();
        $db->table('wishlist_items')->where('user_id', $u->id)->delete();
        $ids = $db->table('products')->select('id')->where('is_active', 1)->limit(10)->get()->getResultArray();
        $this->assertGreaterThanOrEqual(6, count($ids));
        foreach (array_slice($ids, 0, 2) as $r) {
            $this->api('POST', '/api/v1/wishlist', $t, ['product_id' => (int) $r['id']])->assertStatus(201);
        }
        $small = $this->queriesFor('/api/v1/wishlist', $t);
        foreach (array_slice($ids, 2, 6) as $r) {
            $this->api('POST', '/api/v1/wishlist', $t, ['product_id' => (int) $r['id']])->assertStatus(201);
        }
        $this->assertSame($small, $this->queriesFor('/api/v1/wishlist', $t));
    }

    public function testOrdersListsQueryCountIsConstant(): void
    {
        $db = \Config\Database::connect();
        $db->table('products')->whereIn('id', [1, 9])->update(['stock_quantity' => 500, 'is_active' => 1]);
        $u = $this->makeUser('qc_orders@example.com');
        $t = $this->tokenFor($u);
        $admin = $this->tokenFor($this->makeUser('admin@wextechnology.com', 'admin'));
        $place = function (int $n) use ($t): void {
            for ($i = 0; $i < $n; $i++) {
                $this->api('POST', '/api/v1/orders', $t, ['order_type' => 'pickup', 'contact_phone' => '0912345678', 'items' => [['product_id' => 1 + 8 * ($i % 2), 'quantity' => 1]]], ['Idempotency-Key' => 'qc-' . bin2hex(random_bytes(6))])->assertStatus(201);
            }
        };
        $place(2);
        $custSmall  = $this->queriesFor('/api/v1/orders?per_page=50', $t);
        $adminSmall = $this->queriesFor('/api/v1/admin/orders?per_page=50', $admin);
        $place(6);
        $this->assertSame($custSmall, $this->queriesFor('/api/v1/orders?per_page=50', $t), 'customer orders list N+1');
        $this->assertSame($adminSmall, $this->queriesFor('/api/v1/admin/orders?per_page=50', $admin), 'admin orders list N+1');
    }

    public function testAdminProductAndUserListsQueryCountIsConstant(): void
    {
        $admin = $this->tokenFor($this->makeUser('admin@wextechnology.com', 'admin'));
        foreach (['/api/v1/admin/products?per_page=50', '/api/v1/admin/users?per_page=50'] as $path) {
            $before = $this->queriesFor($path, $admin);
            if (str_contains($path, 'products')) {
                for ($i = 0; $i < 6; $i++) {
                    $this->product($i);
                }
            } else {
                for ($i = 0; $i < 6; $i++) {
                    $this->makeUser("qc_u{$i}@example.com");
                }
            }
            $this->assertSame($before, $this->queriesFor($path, $admin), "$path N+1");
        }
    }
}
