<?php

namespace Tests\Feature;

use App\Database\Seeds\AdminSeeder;
use App\Database\Seeds\DatabaseSeeder;
use App\Models\UserModel;
use App\Services\TokenService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/** @internal */
final class PromotionsContractTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private function admin(): array
    {
        $users = new UserModel();
        $a = $users->where('email', 'admin@wextechnology.com')->first();
        if (!$a) {
            (new AdminSeeder())->run();
            $a = $users->where('email', 'admin@wextechnology.com')->first();
        }

        return ['Authorization' => 'Bearer ' . (new TokenService())->generateAccessToken($a)['access_token'], 'Content-Type' => 'application/json'];
    }

    public function testPublicListHasSeededHeroPromos(): void
    {
        $res = $this->get('/api/v1/promotions?placement=home_hero&platform=app');
        $res->assertStatus(200);
        $items = json_decode($res->getJSON(), true)['data'];
        $this->assertGreaterThanOrEqual(2, count($items));
        $this->assertSame('نشط', $items[0]['status']);
        $this->assertArrayNotHasKey('views', $items[0]);
    }

    public function testEventsIncrementCounters(): void
    {
        $id = json_decode($this->get('/api/v1/promotions?placement=home_hero')->getJSON(), true)['data'][0]['id'];
        $this->withBody(json_encode(['type' => 'view']))->post("/api/v1/promotions/{$id}/events")->assertStatus(200);
        $this->withBody(json_encode(['type' => 'click']))->post("/api/v1/promotions/{$id}/events")->assertStatus(200);
        $row = json_decode($this->withHeaders($this->admin())->get("/api/v1/admin/promotions/{$id}")->getJSON(), true)['data'];
        $this->assertGreaterThanOrEqual(1, $row['views']);
        $this->assertGreaterThanOrEqual(1, $row['clicks']);
    }

    public function testAdminCreateValidatesPerFieldInArabic(): void
    {
        $res = $this->withHeaders($this->admin())->withBody(json_encode(['title' => '', 'placement' => 'home_hero', 'action_type' => 'url', 'cta_label' => '']))->post('/api/v1/admin/promotions');
        $res->assertStatus(422);
        $errors = json_decode($res->getJSON(), true)['errors'];
        $this->assertArrayHasKey('title', $errors);
        $this->assertArrayHasKey('action_value', $errors);
    }

    public function testAdminCreateDuplicateToggleDelete(): void
    {
        $h = $this->admin();
        $c = $this->withHeaders($h)->withBody(json_encode([
            'title' => 'عرض اختبار', 'placement' => 'home_strip', 'theme' => 'sun', 'layout' => 'text', 'is_active' => 1,
        ]))->post('/api/v1/admin/promotions');
        $c->assertStatus(201);
        $id = json_decode($c->getJSON(), true)['data']['id'];
        $dup = $this->withHeaders($h)->withBody('{}')->post("/api/v1/admin/promotions/{$id}/duplicate");
        $dup->assertStatus(201);
        $this->assertFalse(json_decode($dup->getJSON(), true)['data']['is_active']);
        $this->withHeaders($h)->withBody('{}')->patch("/api/v1/admin/promotions/{$id}/toggle")->assertStatus(200);
        $this->withHeaders($h)->delete("/api/v1/admin/promotions/{$id}")->assertStatus(200);
    }

    public function testCompareAtMustExceedPriceAndDealsFilterWorks(): void
    {
        $h = $this->admin();
        $cat = (new \App\Models\CategoryModel())->first();
        $bad = $this->withHeaders($h)->withBody(json_encode([
            'name' => 'عرض خاطئ', 'type' => 'phone', 'condition' => 'new', 'category_id' => $cat->id, 'price_aed' => 1000, 'compare_at_price' => 900,
        ]))->post('/api/v1/admin/products');
        $bad->assertStatus(422);
        $this->assertArrayHasKey('compare_at_price', json_decode($bad->getJSON(), true)['errors']);

        $ok = $this->withHeaders($h)->withBody(json_encode([
            'name' => 'جهاز بخصم', 'type' => 'phone', 'condition' => 'new', 'category_id' => $cat->id, 'price_aed' => 1000, 'compare_at_price' => 1200, 'stock_quantity' => 3,
        ]))->post('/api/v1/admin/products');
        $ok->assertStatus(201);
        $deals = json_decode($this->get('/api/v1/products?deal=1&per_page=50')->getJSON(), true)['data'];
        $this->assertNotEmpty($deals);
        foreach ($deals as $d) {
            $this->assertGreaterThan($d['price_sdg'], $d['compare_at_sdg']);
        }
    }
}
