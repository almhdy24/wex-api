<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/** Round C 5.6: GET /products/{id}/user-state is guest-safe (200, both false) and reflects the customer's wishlist/alert. @internal */
final class ProductUserStateTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    public function testGuestGetsFalseFalseWith200(): void
    {
        foreach (['1', 'no-such-product', '999999'] as $id) {
            $r = $this->api('GET', "/api/v1/products/{$id}/user-state");
            $r->assertStatus(200);
            $this->assertSame(['wishlisted' => false, 'alert' => false], $this->json($r)['data'], $id);
        }
        $bad = $this->api('GET', '/api/v1/products/1/user-state', 'not-a-token');
        $bad->assertStatus(200);
        $this->assertSame(['wishlisted' => false, 'alert' => false], $this->json($bad)['data']);
    }

    public function testCustomerStateFollowsWishlistAndAlert(): void
    {
        $t = $this->tokenFor($this->makeUser('ustate@example.com'));
        $this->assertSame(['wishlisted' => false, 'alert' => false], $this->json($this->api('GET', '/api/v1/products/1/user-state', $t))['data']);
        $this->api('POST', '/api/v1/wishlist', $t, ['product_id' => 1])->assertStatus(201);
        $this->assertTrue($this->json($this->api('GET', '/api/v1/products/1/user-state', $t))['data']['wishlisted']);
        $this->assertFalse($this->json($this->api('GET', '/api/v1/products/1/user-state', $t))['data']['alert']);
        $this->assertFalse($this->json($this->api('GET', '/api/v1/products/2/user-state', $t))['data']['wishlisted']);
        \Config\Database::connect()->table('product_alerts')->insert([
            'user_id' => (int) (new \App\Models\UserModel())->where('email', 'ustate@example.com')->first()->id,
            'product_id' => 2, 'type' => 'price_drop', 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $this->assertTrue($this->json($this->api('GET', '/api/v1/products/2/user-state', $t))['data']['alert']);
        $r = $this->api('GET', '/api/v1/products/1/user-state', $t);
        $this->assertStringContainsString('no-store', $r->response()->getHeaderLine('Cache-Control'));
    }
}
