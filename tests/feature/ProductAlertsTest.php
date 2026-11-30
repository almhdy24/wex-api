<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Services\AlertService;
use App\Services\ProductService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/** @internal */
final class ProductAlertsTest extends CIUnitTestCase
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
    private int $aId = 0;
    private int $pid = 3;

    protected function setUp(): void
    {
        parent::setUp();
        $ua = $this->makeUser('al_a@example.com');
        $ub = $this->makeUser('al_b@example.com');
        $this->aId = (int) $ua->id;
        $this->a = $this->tokenFor($ua);
        $this->b = $this->tokenFor($ub);
        $db = \Config\Database::connect();
        $db->table('product_alerts')->whereIn('user_id', [$ua->id, $ub->id])->delete();
        $db->table('notifications')->whereIn('user_id', [$ua->id, $ub->id])->delete();
        $db->table('products')->where('id', $this->pid)->update(['stock_quantity' => 0, 'is_active' => 1, 'price_aed' => 1000]);
        (new \App\Services\SettingService())->set('exchange_rate_sdg', '3000');
    }

    private function notifCount(int $uid): int
    {
        return \Config\Database::connect()->table('notifications')->where('user_id', $uid)
            ->whereIn('type', ['back_in_stock', 'price_alert'])->countAllResults();
    }

    public function testCreateIsUniquePerUserProductType(): void
    {
        $r1 = $this->api('POST', '/api/v1/alerts', $this->a, ['product_id' => $this->pid, 'type' => 'back_in_stock']);
        $r1->assertStatus(201);
        $this->api('POST', '/api/v1/alerts', $this->a, ['product_id' => $this->pid, 'type' => 'back_in_stock'])->assertStatus(201);
        $list = $this->json($this->api('GET', '/api/v1/alerts', $this->a))['data'];
        $this->assertCount(1, $list);
        $this->assertArrayNotHasKey('baseline_price_aed', $list[0]);
    }

    public function testBackInStockNotifiesOnceEvenWithHookAndSweep(): void
    {
        $this->api('POST', '/api/v1/alerts', $this->a, ['product_id' => $this->pid, 'type' => 'back_in_stock'])->assertStatus(201);
        $svc = new ProductService();
        $this->assertSame(0, $this->notifCount($this->aId));
        $svc->updateStock($this->pid, 5);   // hook
        $this->assertSame(1, $this->notifCount($this->aId));
        $svc->updateStock($this->pid, 6);   // again
        (new AlertService())->sweep();      // cron
        (new AlertService())->dispatchForProduct($this->pid);
        $this->assertSame(1, $this->notifCount($this->aId));
        $list = $this->json($this->api('GET', '/api/v1/alerts', $this->a))['data'];
        $this->assertNotNull($list[0]['notified_at']);
    }

    public function testBackInStockRejectedWhenInStock(): void
    {
        \Config\Database::connect()->table('products')->where('id', $this->pid)->update(['stock_quantity' => 3]);
        $this->api('POST', '/api/v1/alerts', $this->a, ['product_id' => $this->pid, 'type' => 'back_in_stock'])->assertStatus(422);
    }

    public function testPriceDropWithTargetAndWithout(): void
    {
        \Config\Database::connect()->table('products')->where('id', $this->pid)->update(['stock_quantity' => 3]);
        $this->api('POST', '/api/v1/alerts', $this->a, ['product_id' => $this->pid, 'type' => 'price_drop'])->assertStatus(201);
        $this->api('POST', '/api/v1/alerts', $this->b, ['product_id' => $this->pid, 'type' => 'price_drop', 'target_price' => 2500000])->assertStatus(201);
        // target above current (3,000,000) is rejected
        $this->api('POST', '/api/v1/alerts', $this->b, ['product_id' => $this->pid, 'type' => 'price_drop', 'target_price' => 9000000])->assertStatus(422);

        (new ProductService())->updateProduct($this->pid, ['price_aed' => 900]); // 2,700,000 SDG: any-drop fires, target 2.5M not yet
        $ub = $this->makeUser('al_b@example.com');
        $this->assertSame(1, $this->notifCount($this->aId));
        $this->assertSame(0, $this->notifCount((int) $ub->id));
        (new ProductService())->updateProduct($this->pid, ['price_aed' => 800]); // 2,400,000: target fires
        (new AlertService())->sweep();
        $this->assertSame(1, $this->notifCount($this->aId));
        $this->assertSame(1, $this->notifCount((int) $ub->id));
        $body = \Config\Database::connect()->table('notifications')->where('user_id', $this->aId)->get()->getRow()->body;
        $this->assertStringNotContainsString('AED', $body);
    }

    public function testDeleteIsOwnerOnly(): void
    {
        $id = $this->json($this->api('POST', '/api/v1/alerts', $this->a, ['product_id' => $this->pid, 'type' => 'back_in_stock']))['data']['id'];
        $this->api('DELETE', '/api/v1/alerts/' . $id, $this->b)->assertStatus(404);
        $this->assertCount(1, $this->json($this->api('GET', '/api/v1/alerts', $this->a))['data']);
        $this->api('DELETE', '/api/v1/alerts/' . $id, $this->a)->assertStatus(200);
        $this->assertCount(0, $this->json($this->api('GET', '/api/v1/alerts', $this->a))['data']);
    }

    public function testValidation(): void
    {
        $r = $this->api('POST', '/api/v1/alerts', $this->a, ['product_id' => $this->pid, 'type' => 'nope']);
        $r->assertStatus(422);
        $this->assertArrayHasKey('type', $this->json($r)['error']['fields']);
    }
}
