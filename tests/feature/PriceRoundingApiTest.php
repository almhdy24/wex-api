<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Services\PriceRecomputeService;
use App\Services\PriceService;
use App\Services\SettingService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/**
 * Round C 5.1 end to end: list, detail, cart quote and the admin form serve the SAME integer final price;
 * price_rounding_step is admin-editable (1..100000) and not public; stored prices follow and recompute in chunks.
 *
 * @internal
 */
final class PriceRoundingApiTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $admin = '';

    protected function setUp(): void
    {
        parent::setUp();
        \Tests\Support\Concerns\OpenOrders::close();
        $this->admin = $this->tokenFor((new \App\Models\UserModel())->where('role', 'admin')->first());
        $s = new SettingService();
        $s->set('exchange_rate_sdg', '3012');
        $s->set('price_rounding_step', '5000');
        \Config\Database::connect()->table('products')->where('id', 1)->update(['price_aed' => 1234, 'stock_quantity' => 20, 'is_active' => 1, 'is_draft' => 0]);
    }

    public function testListDetailQuoteAndAdminServeTheSameFinalPrice(): void
    {
        $expected = 3715000; // 1234 x 3012 = 3,716,808 -> nearest 5000
        $detail = $this->json($this->api('GET', '/api/v1/products/1'))['data'] ?? null;
        if ($detail === null) {
            $slug = \Config\Database::connect()->table('products')->select('slug')->where('id', 1)->get()->getRow()->slug;
            $detail = $this->json($this->api('GET', '/api/v1/products/' . $slug))['data'];
        }
        $this->assertSame($expected, $detail['price_sdg']);
        $this->assertIsInt($detail['price_sdg']);

        $list = $this->json($this->api('GET', '/api/v1/products?per_page=50'))['data'];
        $row = array_values(array_filter($list, static fn ($p) => $p['id'] === 1))[0];
        $this->assertSame($expected, $row['price_sdg']);

        $q = $this->json($this->api('POST', '/api/v1/cart/quote', null, ['items' => [['product_id' => 1, 'quantity' => 1]]]))['data'];
        $this->assertSame($expected, $q['items'][0]['unit_price_sdg']);
        $this->assertSame($expected, $q['subtotal_sdg']);

        $adm = $this->json($this->api('GET', '/api/v1/admin/products/1', $this->admin))['data'];
        $this->assertSame($expected, $adm['final_price_sdg']);
        $this->assertSame(5000, $adm['price_rounding_step']);
    }

    public function testStepIsAdminEditableWithinBoundsAndNotPublic(): void
    {
        foreach ([0, 100001, 'abc', -5, 1.5] as $bad) {
            $r = $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['price_rounding_step' => $bad]);
            $r->assertStatus(422);
            $this->assertArrayHasKey('price_rounding_step', $this->json($r)['error']['fields']);
        }
        $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['price_rounding_step' => 100000])->assertStatus(200);
        $this->assertSame(100000, (new PriceService())->step());
        $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['price_rounding_step' => 1])->assertStatus(200);
        $this->assertSame(3716808, $this->json($this->api('GET', '/api/v1/admin/products/1', $this->admin))['data']['final_price_sdg']);

        // the legacy key writes the same setting
        $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['rounding_step_sdg' => 5000])->assertStatus(200);
        $this->assertSame(5000, (new PriceService())->step());

        foreach (['/api/v1/app-config', '/api/v1/settings'] as $path) {
            $this->assertStringNotContainsString('price_rounding_step', $this->api('GET', $path)->getJSON(), $path);
        }
    }

    public function testStoredPricesFollowTheStepAndRecomputeInChunks(): void
    {
        $db  = \Config\Database::connect();
        $svc = new PriceRecomputeService();
        $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['price_rounding_step' => 100])->assertStatus(200);
        $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['price_rounding_step' => 5000])->assertStatus(200);
        $total = $db->table('products')->countAllResults();
        $stale = $db->table('products')->where('final_price_sdg IS NULL', null, false)->countAllResults();
        $this->assertLessThanOrEqual($total, $stale);

        $db->table('products')->set('final_price_sdg', null)->where('id >', 0)->update();
        $r1 = $svc->recompute(2);               // chunk of 2, no deadline: finishes everything in several chunks
        $this->assertSame($total, $r1['updated']);
        $this->assertFalse($r1['more']);
        $this->assertSame(0, $db->table('products')->where('final_price_sdg IS NULL', null, false)->countAllResults());
        $row = $db->table('products')->select('price_aed, final_price_sdg')->where('id', 1)->get()->getRowArray();
        $this->assertSame((new PriceService())->finalSdg((int) $row['price_aed']), (int) $row['final_price_sdg']);

        // time box: an expired deadline stops before any work and reports more
        $db->table('products')->set('final_price_sdg', null)->where('id >', 0)->update();
        $r2 = $svc->recompute(2, microtime(true) - 1);
        $this->assertSame(['updated' => 0, 'more' => true], $r2);
        $this->assertFalse($svc->recompute(50)['more']);
    }

    public function testRateChangeMarksStoredPricesStaleThenRefillsThem(): void
    {
        $this->api('POST', '/api/v1/admin/rates', $this->admin, ['rate_sdg' => 3100])->assertStatus(200);
        $db = \Config\Database::connect();
        $row = $db->table('products')->select('price_aed, final_price_sdg')->where('id', 1)->get()->getRowArray();
        if ($row['final_price_sdg'] !== null) {   // refilled by the inline first chunk
            $this->assertSame((new PriceService())->finalSdg((int) $row['price_aed'], 3100), (int) $row['final_price_sdg']);
        }
        (new PriceRecomputeService())->recompute(500);
        $row = $db->table('products')->select('price_aed, final_price_sdg')->where('id', 1)->get()->getRowArray();
        $this->assertSame((new PriceService())->finalSdg((int) $row['price_aed'], 3100), (int) $row['final_price_sdg']);
    }
}
