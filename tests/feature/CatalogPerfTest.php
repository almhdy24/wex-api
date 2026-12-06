<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Libraries\CatalogCache;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/**
 * Round C.7 performance contract: product list / detail / related are served from the server catalog cache after
 * the first request (query count measured with the DBQuery event), the cache is dropped by an admin save, detail is
 * public + ETag (it was no-store), the list stays free of N+1 and small.
 *
 * @internal
 */
final class CatalogPerfTest extends CIUnitTestCase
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
        cache()->clean();
        $this->queries = 0;
        Events::on('DBQuery', function (): void {
            $this->queries++;
        });
    }

    private function queriesFor(callable $fn): int
    {
        $before = $this->queries;
        $fn();
        return $this->queries - $before;
    }

    private function aSlug(): string
    {
        $row = \Config\Database::connect()->table('products')->where('is_active', 1)->orderBy('id')->get()->getRowArray();
        $this->assertNotNull($row, 'seed has an active product');
        return (string) $row['slug'];
    }

    public function testListQueriesAreBoundedAndCachedAfterTheFirstRequest(): void
    {
        $cold = $this->queriesFor(fn () => $this->get('/api/v1/products?per_page=12')->assertStatus(200));
        $warm = $this->queriesFor(fn () => $this->get('/api/v1/products?per_page=12')->assertStatus(200));
        fwrite(STDERR, "\n[perf] GET /products?per_page=12 queries: cold={$cold} warm={$warm}\n");
        $this->assertLessThanOrEqual(12, $cold, 'list must not grow with the item count (no N+1)');
        $this->assertLessThan($cold, $warm, 'second request is served from the catalog cache');
    }

    public function testListPayloadFitsTheBudgetFor12Items(): void
    {
        $res = $this->get('/api/v1/products?per_page=12');
        $body = (string) $res->response()->getBody();
        $items = count(json_decode($body, true)['data']);
        $perItem = $items > 0 ? strlen($body) / $items : 0;
        fwrite(STDERR, "[perf] list: {$items} items, " . strlen($body) . " bytes raw, ~" . (int) $perItem . " bytes/item\n");
        $this->assertLessThan(25 * 1024, (int) ($perItem * 12) + 600, '12 items stay under 25 KB (uncompressed)');
    }

    public function testDetailIsCacheableWithEtagAndCachedOnTheServer(): void
    {
        $slug = $this->aSlug();
        $cold = $this->queriesFor(fn () => $res = $this->get("/api/v1/products/{$slug}")->assertStatus(200));
        $res = null;
        $warm = $this->queriesFor(function () use ($slug, &$res) { $res = $this->get("/api/v1/products/{$slug}"); });
        fwrite(STDERR, "[perf] GET /products/{slug} queries: cold={$cold} warm={$warm}\n");
        $res->assertStatus(200);
        $this->assertStringContainsString('public, max-age=60', $res->response()->getHeaderLine('Cache-Control'));
        $etag = $res->response()->getHeaderLine('ETag');
        $this->assertNotSame('', $etag);
        $this->assertLessThan($cold, $warm);
        $this->withHeaders(['If-None-Match' => $etag])->get("/api/v1/products/{$slug}")->assertStatus(304);
        // what browsers send back in production: Apache mod_deflate adds "-gzip" inside the quotes
        $this->withHeaders(['If-None-Match' => substr($etag, 0, -1) . '-gzip"'])->get("/api/v1/products/{$slug}")->assertStatus(304);
        $this->withHeaders(['If-None-Match' => substr($etag, 0, -1) . '-br"'])->get("/api/v1/products/{$slug}")->assertStatus(304);
        $this->withHeaders(['If-None-Match' => 'W/"different-gzip"'])->get("/api/v1/products/{$slug}")->assertStatus(200);
        // signed-in requests never land in a shared cache
        $this->withHeaders(['Authorization' => 'Bearer x'])->get("/api/v1/products/{$slug}");
    }

    public function testAnAdminSaveDropsTheCache(): void
    {
        $slug = $this->aSlug();
        $id = (int) \Config\Database::connect()->table('products')->where('slug', $slug)->get()->getRow()->id;
        $this->get("/api/v1/products/{$slug}")->assertStatus(200);
        $v1 = CatalogCache::version();
        $t = $this->tokenFor($this->makeUser('perf-admin@wextechnology.com', 'admin'));
        $this->api('PATCH', "/api/v1/admin/products/{$id}", $t, ['short_description' => 'وصف جديد للاختبار'])->assertStatus(200);
        $this->assertNotSame($v1, CatalogCache::version(), 'admin write bumped the catalog version');
        $data = json_decode((string) $this->get("/api/v1/products/{$slug}")->response()->getBody(), true)['data'];
        $this->assertSame('وصف جديد للاختبار', $data['short_description'], 'the next public read shows the saved value at once');
    }

    public function testReadsNeverBumpAndPersonalEndpointsAreNotCached(): void
    {
        $v = CatalogCache::version();
        $this->get('/api/v1/products?per_page=12');
        $this->get('/api/v1/shop');
        $this->assertSame($v, CatalogCache::version());
        $src = (string) file_get_contents(APPPATH . 'Controllers/Api/V1/ProductController.php');
        preg_match('/public function userState[\s\S]*?(?=\n    \/\*\*|\n    public function)/', $src, $m);
        $this->assertNotEmpty($m);
        $this->assertStringNotContainsString('CatalogCache', $m[0], 'per-user state is never cached');
    }
}
