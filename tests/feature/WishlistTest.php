<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/** @internal */
final class WishlistTest extends CIUnitTestCase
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

    protected function setUp(): void
    {
        parent::setUp();
        $ua = $this->makeUser('wl_a@example.com');
        $ub = $this->makeUser('wl_b@example.com');
        $this->aId = (int) $ua->id;
        $this->a = $this->tokenFor($ua);
        $this->b = $this->tokenFor($ub);
        \Config\Database::connect()->table('wishlist_items')->whereIn('user_id', [$ua->id, $ub->id])->delete();
    }

    public function testRequiresAuth(): void
    {
        $this->api('GET', '/api/v1/wishlist')->assertStatus(401);
        $this->api('POST', '/api/v1/wishlist', null, ['product_id' => 1])->assertStatus(401);
    }

    public function testAddIsIdempotentAndListed(): void
    {
        $this->api('POST', '/api/v1/wishlist', $this->a, ['product_id' => 1])->assertStatus(201);
        $this->api('POST', '/api/v1/wishlist', $this->a, ['product_id' => 1])->assertStatus(201);
        $j = $this->json($this->api('GET', '/api/v1/wishlist', $this->a));
        $this->assertSame([1], $j['data']['ids']);
        $this->assertCount(1, $j['data']['items']);
        $this->assertStringNotContainsStringIgnoringCase('price_aed', json_encode($j));
        $this->assertSame(1, \Config\Database::connect()->table('wishlist_items')->where('user_id', $this->aId)->countAllResults());
    }

    public function testListsAreIsolatedPerUser(): void
    {
        $this->api('POST', '/api/v1/wishlist', $this->a, ['product_id' => 2])->assertStatus(201);
        $jb = $this->json($this->api('GET', '/api/v1/wishlist', $this->b));
        $this->assertSame([], $jb['data']['ids']);
        // B deleting A's product id removes nothing of A's.
        $this->api('DELETE', '/api/v1/wishlist/2', $this->b)->assertStatus(200);
        $ja = $this->json($this->api('GET', '/api/v1/wishlist', $this->a));
        $this->assertSame([2], $ja['data']['ids']);
        $this->api('DELETE', '/api/v1/wishlist/2', $this->a)->assertStatus(200);
        $ja = $this->json($this->api('GET', '/api/v1/wishlist', $this->a));
        $this->assertSame([], $ja['data']['ids']);
    }

    public function testRejectsBadAndUnknownProducts(): void
    {
        $r = $this->api('POST', '/api/v1/wishlist', $this->a, ['product_id' => 'abc']);
        $r->assertStatus(422);
        $this->assertSame('VALIDATION_FAILED', $this->json($r)['error']['code']);
        $this->assertArrayHasKey('product_id', $this->json($r)['error']['fields']);
        $this->api('POST', '/api/v1/wishlist', $this->a, ['product_id' => 99999999])->assertStatus(404);
    }
}
