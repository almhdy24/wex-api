<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Round C.6: ETag + short Cache-Control on public GETs, 304 on If-None-Match, never public for credentialed requests.
 *
 * @internal
 */
final class PublicCacheHeadersTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    /** @return list<array{string}> */
    public static function paths(): array
    {
        return [['/api/v1/categories'], ['/api/v1/brands'], ['/api/v1/shop'], ['/api/v1/promotions'], ['/api/v1/products/facets']];
    }

    /** @dataProvider paths */
    public function testEtagCacheControlAnd304(string $path): void
    {
        $r = $this->get($path);
        $r->assertStatus(200);
        $etag = $r->response()->getHeaderLine('ETag');
        $this->assertNotSame('', $etag, "$path ETag");
        $cc = $r->response()->getHeaderLine('Cache-Control');
        // /promotions revalidates every time (max-age=0) so a saved banner is never stale; the rest keep 60 s
        $this->assertStringContainsString($path === '/api/v1/promotions' ? 'max-age=0' : 'max-age=60', $cc);
        $this->assertStringContainsString('public', $cc);
        $r2 = $this->withHeaders(['If-None-Match' => $etag])->get($path);
        $r2->assertStatus(304);
        $this->assertSame('', (string) $r2->response()->getBody());
    }

    /** @dataProvider paths */
    public function testCredentialedRequestsAreNeverPublic(string $path): void
    {
        $r  = $this->withHeaders(['Authorization' => 'Bearer junk'])->get($path);
        $cc = $r->response()->getHeaderLine('Cache-Control');
        $this->assertStringNotContainsString('public', $cc, $path);
    }

    public function testUserSpecificEndpointsStayPrivateNoStore(): void
    {
        $r = $this->get('/api/v1/products/1/user-state');
        $this->assertStringContainsString('no-store', $r->response()->getHeaderLine('Cache-Control'));
    }
}
