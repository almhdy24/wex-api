<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Services\SettingService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Wex;
use Tests\Support\Concerns\StoreFixtures;

/**
 * Round C.5 (c): recent purchases are always derived from a real confirmed order (there is no free-text entry),
 * are shown anonymised (area only), and sit behind the admin switch recent_purchases_enabled (default off).
 *
 * @internal
 */
final class RecentPurchasesRulesTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    /** @var list<int> */
    private array $orderIds = [];
    private ?int $zoneId = null;

    protected function tearDown(): void
    {
        $db = \Config\Database::connect();
        if ($this->orderIds) {
            $db->table('order_items')->whereIn('order_id', $this->orderIds)->delete();
            $db->table('orders')->whereIn('id', $this->orderIds)->delete();
        }
        if ($this->zoneId) {
            $db->table('shipping_zones')->where('id', $this->zoneId)->delete();
        }
        $db->table('settings')->whereIn('key', ['recent_purchases_enabled', 'ticker_enabled'])->delete();
        parent::tearDown();
    }

    private function order(string $status, ?int $zone, string $name): int
    {
        $db  = \Config\Database::connect();
        $at  = gmdate('Y-m-d H:i:s', time() + 7200);
        $user = $this->makeUser('rp-rules@example.com');
        $db->table('orders')->insert([
            'order_number' => 'WEX-RP-' . substr(md5($name . microtime()), 0, 8), 'user_id' => $user->id, 'status' => $status,
            'delivery_type' => $zone ? Wex::DELIVERY_TYPE_DELIVERY : Wex::DELIVERY_TYPE_PICKUP, 'shipping_zone_id' => $zone,
            'delivery_address' => $zone ? 'شارع سري رقم 12 خلف المسجد' : null, 'delivery_phone' => '0912345678',
            'rate_sdg_snapshot' => 750, 'app_discount_percent_snapshot' => 0, 'subtotal_aed' => 100, 'subtotal_sdg' => 75000,
            'discount_sdg' => 0, 'delivery_fee_sdg' => 0, 'total_sdg' => 75000, 'ticker_hidden' => 0,
            'lock_expires_at' => gmdate('Y-m-d H:i:s', time() + 3600), 'created_at' => $at, 'updated_at' => $at,
        ]);
        $id = (int) $db->insertID();
        $db->table('order_items')->insert(['order_id' => $id, 'product_id' => 1, 'product_name_snapshot' => $name, 'product_type_snapshot' => 'laptop', 'unit_price_aed' => 100, 'quantity' => 1, 'line_total_aed' => 100]);
        $this->orderIds[] = $id;

        return $id;
    }

    /** @return list<array<string,mixed>> */
    private function feed(): array
    {
        return json_decode($this->get('/api/v1/recent-purchases')->getJSON(), true)['data'];
    }

    public function testOffByDefaultAndTheShopFlagSaysSo(): void
    {
        $this->order(Wex::ORDER_STATUS_COMPLETED, null, 'RP-default-off');
        $this->assertSame([], $this->feed());
        $shop = json_decode($this->get('/api/v1/shop')->getJSON(), true)['data'];
        $this->assertFalse($shop['recent_purchases_enabled']);
        $this->assertFalse($shop['ticker_enabled'], 'legacy alias');
    }

    public function testOnlyConfirmedFamilyOrdersAppearWithAnAreaOnlyLabel(): void
    {
        (new SettingService())->set('recent_purchases_enabled', '1');
        $db = \Config\Database::connect();
        $db->table('shipping_zones')->insert(['state_name_ar' => 'ولاية اختبار المشتريات', 'fee_sdg' => 1000, 'is_active' => 1, 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $this->zoneId = (int) $db->insertID();

        $this->order(Wex::ORDER_STATUS_CONFIRMED, $this->zoneId, 'RP-confirmed');
        $this->order(Wex::ORDER_STATUS_READY_FOR_PICKUP, null, 'RP-ready');
        $this->order(Wex::ORDER_STATUS_OUT_FOR_DELIVERY, $this->zoneId, 'RP-out');
        $this->order(Wex::ORDER_STATUS_COMPLETED, null, 'RP-completed');
        foreach ([Wex::ORDER_STATUS_PENDING_PAYMENT, Wex::ORDER_STATUS_PAYMENT_REVIEW, Wex::ORDER_STATUS_CANCELLED, Wex::ORDER_STATUS_EXPIRED] as $s) {
            $this->order($s, null, 'RP-no-' . $s);
        }

        $feed  = $this->feed();
        $names = array_column($feed, 'product_name');
        foreach (['RP-confirmed', 'RP-ready', 'RP-out', 'RP-completed'] as $n) {
            $this->assertContains($n, $names, $n);
        }
        $this->assertSame([], array_filter($names, static fn ($n) => str_starts_with((string) $n, 'RP-no-')), 'unconfirmed orders never show');

        $byName = array_column($feed, null, 'product_name');
        $this->assertSame('عميل من ولاية اختبار المشتريات', $byName['RP-confirmed']['label']);
        $this->assertSame('عميل', $byName['RP-ready']['label'], 'pickup orders carry no area');
        foreach ($feed as $item) {
            $this->assertSame(['label', 'product_name', 'purchased_at', 'thumbnail'], $this->sortedKeys($item));
        }
        $raw = (string) $this->get('/api/v1/recent-purchases')->getJSON();
        foreach (['شارع سري', '0912345678', 'rp-rules@example.com', 'WEX-RP-'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
    }

    public function testAdminSwitchWritesTheNewKeyAndAcceptsTheLegacyName(): void
    {
        $admin = $this->tokenFor((new \App\Models\UserModel())->where('role', 'admin')->first());
        $this->api('PATCH', '/api/v1/admin/recent-purchases/settings', $admin, ['recent_purchases_enabled' => true])->assertStatus(200);
        $this->assertSame('1', (string) (new SettingService())->get('recent_purchases_enabled'));
        $this->api('PATCH', '/api/v1/admin/recent-purchases/settings', $admin, ['ticker_enabled' => false])->assertStatus(200);
        $this->assertSame('0', (string) (new SettingService())->get('recent_purchases_enabled'));
        $this->api('PATCH', '/api/v1/admin/recent-purchases/settings', $admin, ['nothing' => 1])->assertStatus(422);

        $s = json_decode($this->api('GET', '/api/v1/admin/settings', $admin)->getJSON(), true)['data'];
        $this->assertFalse((bool) $s['recent_purchases_enabled']);
        $this->assertFalse((bool) $s['ticker_enabled'], 'admin settings keep the legacy alias for the current admin page');
    }

    public function testToggleHideRefusesAnOrderThatCannotBeShown(): void
    {
        $admin = $this->tokenFor((new \App\Models\UserModel())->where('role', 'admin')->first());
        $pending = $this->order(Wex::ORDER_STATUS_PENDING_PAYMENT, null, 'RP-pending');
        $this->api('PATCH', "/api/v1/admin/recent-purchases/{$pending}/toggle-hide", $admin)->assertStatus(422);
        $done = $this->order(Wex::ORDER_STATUS_COMPLETED, null, 'RP-done');
        $this->api('PATCH', "/api/v1/admin/recent-purchases/{$done}/toggle-hide", $admin)->assertStatus(200);
    }

    public function testMigrationCopiesTheOldSwitchOnceAndDownRemovesIt(): void
    {
        require_once APPPATH . 'Database/Migrations/2026-12-16-000002_AddRecentPurchasesEnabledSetting.php';
        $db = \Config\Database::connect();
        $m  = new \App\Database\Migrations\AddRecentPurchasesEnabledSetting(\Config\Database::forge());
        $db->table('settings')->whereIn('key', ['recent_purchases_enabled', 'ticker_enabled'])->delete();

        $m->up();
        $this->assertSame('0', (string) $db->table('settings')->where('key', 'recent_purchases_enabled')->get()->getRow()->value, 'no old row: OFF');
        $db->table('settings')->where('key', 'recent_purchases_enabled')->delete();
        $db->table('settings')->insert(['key' => 'ticker_enabled', 'value' => '1', 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $m->up();
        $m->up();
        $this->assertSame(1, $db->table('settings')->where('key', 'recent_purchases_enabled')->countAllResults());
        $this->assertSame('1', (string) $db->table('settings')->where('key', 'recent_purchases_enabled')->get()->getRow()->value);
        $m->down();
        $this->assertSame(0, $db->table('settings')->where('key', 'recent_purchases_enabled')->countAllResults());
    }

    /** @return list<string> */
    private function sortedKeys(array $a): array
    {
        $k = array_keys($a);
        sort($k);

        return $k;
    }
}
