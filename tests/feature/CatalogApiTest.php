<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Services\CatalogIndexService;
use App\Services\SpecSchemaService;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Phase 1.3 catalog API: facets, spec filters, cursor paging, compare, suggestions, related, cache headers,
 * private-field leak matrix, query counts. In-memory testing DB only.
 *
 * @internal
 */
final class CatalogApiTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private const SENTINEL = 'PRIVSENTINEL-7731';

    /** @var list<int> laptop ids used by the fixtures */
    private array $lap = [];
    private string $chargerKey = '';

    /** Every test runs in a transaction that is rolled back: the testing sqlite file is shared. */
    protected function tearDown(): void
    {
        \Config\Database::connect()->transRollback();
        SpecSchemaService::flush();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $db = \Config\Database::connect();
        SpecSchemaService::flush();
        $db->transBegin();
        $this->lap = array_map('intval', array_column($db->table('products')->select('id')->where('type', 'laptop')->where('is_active', 1)->orderBy('id')->get(8)->getResultArray(), 'id'));
        $this->assertGreaterThanOrEqual(6, count($this->lap));
        $ssd = $db->table('spec_options')->select('value')->where('field_id', $db->table('spec_fields')->select('id')->where('key', 'storage_type')->where('category_id', 1)->get()->getRow()->id)->orderBy('sort')->get(2)->getResultArray();
        [$s1, $s2] = [$ssd[0]['value'], $ssd[1]['value']];
        $priv = $db->table('spec_fields')->select('key')->where('is_private', 1)->get(1)->getRow();
        $ram = ['8', '8', '8', '16', '16', '16', '32'];
        foreach ($this->lap as $i => $id) {
            $sd = ['cpu_brand' => 'intel'];
            if (isset($ram[$i])) {
                $sd['ram_gb'] = $ram[$i];
                $sd['storage_type'] = $i % 2 ? [$s1] : [$s1, $s2];
            }
            if ($priv) {
                $sd[$priv->key] = self::SENTINEL;
            }
            $db->table('products')->where('id', $id)->update([
                'spec_data' => json_encode($sd), 'serial_number' => self::SENTINEL, 'private_notes' => self::SENTINEL,
                'created_at' => '2026-01-01 10:00:00', // ties on purpose: the id tie-breaker must keep pages stable
            ]);
        }
        $this->lap = array_slice($this->lap, 0, 8);
        $acc = $db->table('products')->select('id')->where('type', 'accessory')->where('is_active', 1)->orderBy('id')->get(3)->getResultArray();
        $t = $db->table('product_types')->select('key')->where('id', 5)->get()->getRow();
        $this->chargerKey = (string) $t->key;
        foreach ($acc as $i => $a) {
            $db->table('products')->where('id', $a['id'])->update(['subcategory' => $this->chargerKey, 'spec_data' => json_encode(['wattage' => [20, 45, 65][$i]])]);
        }
        (new CatalogIndexService())->rebuildAll(100);
    }

    private function get2(string $url, array $headers = []): array
    {
        $r = ($headers === [] ? $this : $this->withHeaders($headers))->get($url);
        return ['status' => $r->response()->getStatusCode(), 'body' => json_decode($r->getJSON() ?: '[]', true), 'res' => $r->response(), 'raw' => (string) $r->response()->getBody()];
    }

    private function ids(array $r): array
    {
        return array_map('intval', array_column($r['body']['data'], 'id'));
    }

    private function facet(array $r, string $key): ?array
    {
        foreach ($r['body']['data']['facets'] as $f) {
            if ($f['key'] === $key) {
                return $f;
            }
        }
        return null;
    }

    private function counts(?array $facet): array
    {
        $o = [];
        foreach ($facet['options'] ?? [] as $x) {
            $o[$x['value']] = $x['count'];
        }
        ksort($o);
        return $o;
    }

    // ---------------------------------------------------------------- facets

    public function testFacetCountsMatchBruteForce(): void
    {
        $db = \Config\Database::connect();
        $r = $this->get2('/api/v1/products/facets?category=laptops');
        $this->assertSame(200, $r['status']);
        $expected = [];
        foreach ($db->table('products')->select('spec_data')->where('category_id', 1)->where('is_active', 1)->where('deleted_at', null)->get()->getResultArray() as $p) {
            $v = json_decode((string) $p['spec_data'], true)['ram_gb'] ?? null;
            if ($v !== null) {
                $expected[$v] = ($expected[$v] ?? 0) + 1;
            }
        }
        ksort($expected);
        $this->assertEquals($expected, $this->counts($this->facet($r, "ram_gb")));
        $this->assertEquals([8 => 3, 16 => 3, 32 => 1], $expected);
        $this->assertSame(8, $r['body']['data']['total']);
    }

    public function testFacetsAreDisjunctiveAndRestrictOtherFields(): void
    {
        $r = $this->get2('/api/v1/products/facets?category=laptops&spec[ram_gb]=16');
        $this->assertSame(3, $r['body']['data']['total']);
        // own field ignores its own selection, so alternatives keep their counts and the selection is flagged
        $ram = $this->facet($r, 'ram_gb');
        $this->assertEquals([8 => 3, 16 => 3, 32 => 1], $this->counts($ram));
        $sel = array_column(array_filter($ram['options'], static fn ($o) => $o['selected']), 'value');
        $this->assertSame(['16'], array_values($sel));
        // another field is counted over the 16GB products only
        $st = $this->counts($this->facet($r, 'storage_type'));
        $this->assertSame(3, max($st));
        // multi value = OR
        $r2 = $this->get2('/api/v1/products/facets?category=laptops&spec[ram_gb][]=16&spec[ram_gb][]=32');
        $this->assertSame(4, $r2['body']['data']['total']);
    }

    public function testNumberRangeFacetAndFilter(): void
    {
        $r = $this->get2('/api/v1/products/facets?type=' . $this->chargerKey);
        $f = $this->facet($r, 'wattage');
        $this->assertSame(20, $f['range']['min']);
        $this->assertSame(65, $f['range']['max']);
        $this->assertSame(3, array_sum(array_column($f['range']['buckets'], 'count')));
        $l = $this->get2('/api/v1/products?type=' . $this->chargerKey . '&spec[wattage][min]=30');
        $this->assertCount(2, $l['body']['data']);
        $l = $this->get2('/api/v1/products?type=' . $this->chargerKey . '&spec[wattage][min]=30&spec[wattage][max]=50');
        $this->assertCount(1, $l['body']['data']);
    }

    public function testSpecFilterValidationUsesErrorContract(): void
    {
        $r = $this->get2('/api/v1/products?category=laptops&spec[nope]=1');
        $this->assertSame(422, $r['status']);
        $this->assertArrayHasKey('code', $r['body']['error']);
        $this->assertArrayHasKey('spec[nope]', $r['body']['error']['fields']);
        $this->assertNotEmpty($r['body']['error']['request_id']);
        $this->assertSame(422, $this->get2('/api/v1/products?category=laptops&spec=x')['status']);
    }

    public function testSpecFilterListMatchesFacetCount(): void
    {
        $l = $this->get2('/api/v1/products?category=laptops&spec[ram_gb]=16&per_page=50');
        $this->assertCount(3, $l['body']['data']);
        $this->assertSame(3, $l['body']['meta']['total']);
        $l = $this->get2('/api/v1/products?category=laptops&spec[ram_gb]=8&spec[storage_type]=' . $this->firstStorage() . '&per_page=50');
        $this->assertLessThanOrEqual(3, count($l['body']['data']));
    }

    private function firstStorage(): string
    {
        return (string) \Config\Database::connect()->table('spec_index')->select('value')->where('field_key', 'storage_type')->get(1)->getRow()->value;
    }

    // ---------------------------------------------------------------- cursor + sort

    public function testCursorWalkEqualsPageModeForEverySort(): void
    {
        foreach (['newest', 'price_asc', 'price_desc', 'featured'] as $sort) {
            $all = $this->ids($this->get2("/api/v1/products?sort={$sort}&per_page=50"));
            $walk = [];
            $cursor = null;
            $guard = 0;
            do {
                $r = $this->get2("/api/v1/products?sort={$sort}&limit=3" . ($cursor ? '&cursor=' . rawurlencode($cursor) : ''));
                $this->assertSame(200, $r['status']);
                $walk = array_merge($walk, $this->ids($r));
                $cursor = $r['body']['meta']['next_cursor'];
                $this->assertLessThanOrEqual(3, count($r['body']['data']));
            } while ($cursor !== null && ++$guard < 30);
            $this->assertSame($all, $walk, "cursor walk differs for sort {$sort}");
            $this->assertSame(count($walk), count(array_unique($walk)));
        }
    }

    public function testCursorIsStableWhenNewProductsArrive(): void
    {
        $first = $this->get2('/api/v1/products?sort=newest&limit=3');
        $seen = $this->ids($first);
        $db = \Config\Database::connect();
        $row = $db->table('products')->where('id', $seen[0])->get()->getRowArray();
        unset($row['id']);
        $row['slug'] = 'cursor-new-' . uniqid();
        $row['sku'] = null;
        $row['created_at'] = '2030-01-01 00:00:00';
        $db->table('products')->insert($row);
        $second = $this->get2('/api/v1/products?sort=newest&limit=3&cursor=' . rawurlencode($first['body']['meta']['next_cursor']));
        $this->assertSame([], array_intersect($seen, $this->ids($second)), 'no row repeats after an insert at the head');
    }

    public function testCursorRejectsTamperingAndMismatch(): void
    {
        $first = $this->get2('/api/v1/products?limit=2');
        $c = $first['body']['meta']['next_cursor'];
        $this->assertStringNotContainsString('price', base64_decode(strtr(explode('.', $c)[0], '-_', '+/')));
        $this->assertSame(422, $this->get2('/api/v1/products?limit=2&cursor=' . rawurlencode($c . 'x'))['status']);
        $this->assertSame(422, $this->get2('/api/v1/products?limit=2&sort=price_asc&cursor=' . rawurlencode($c))['status']);
        $this->assertSame(422, $this->get2('/api/v1/products?limit=2&condition=new&cursor=' . rawurlencode($c))['status']);
        $err = $this->get2('/api/v1/products?cursor=garbage')['body']['error'];
        $this->assertArrayHasKey('cursor', $err['fields']);
    }

    public function testLimitCapAndLegacyPagingStillWork(): void
    {
        $r = $this->get2('/api/v1/products?limit=500');
        $this->assertSame(50, $r['body']['meta']['limit']);
        $this->assertTrue(isset($r['body']['meta']['total']));
        $legacy = $this->get2('/api/v1/products?page=2&per_page=2');
        $this->assertSame(2, $legacy['body']['meta']['page']);
        $this->assertSame(2, $legacy['body']['meta']['per_page']);
        $this->assertArrayHasKey('total_pages', $legacy['body']['meta']);
    }

    // ---------------------------------------------------------------- compare / related / suggestions

    public function testCompareAlignsRowsAndFlagsDifferences(): void
    {
        $ids = [$this->lap[0], $this->lap[3], $this->lap[6]]; // ram 8, 16, 32 ; same cpu brand
        $r = $this->get2('/api/v1/products/compare?ids=' . implode(',', $ids));
        $this->assertSame(200, $r['status']);
        $d = $r['body']['data'];
        $this->assertSame($ids, array_map(static fn ($p) => $p['id'], $d['products']));
        $rows = array_column($d['rows'], null, 'key');
        $this->assertSame(['8', '16', '32'], array_map(static fn ($v) => preg_replace('/\D.*/', '', (string) $v), $rows['ram_gb']['values']));
        $this->assertTrue($rows['ram_gb']['different']);
        $this->assertFalse($rows['cpu_brand']['different']);
        foreach ($d['rows'] as $row) {
            $this->assertCount(3, $row['values'], 'every row has one cell per product');
            $this->assertNotSame('', $row['label']);
        }
        $this->assertSame(422, $this->get2('/api/v1/products/compare?ids=1')['status']);
        $this->assertSame(422, $this->get2('/api/v1/products/compare?ids=1,2,3,4')['status']);
        $this->assertSame(422, $this->get2('/api/v1/products/compare?ids=1,x')['status']);
        $dropped = $this->get2('/api/v1/products/compare?ids=' . $ids[0] . ',999999,' . $ids[1]); // a deleted id is dropped silently
        $this->assertSame(200, $dropped['status']);
        $this->assertSame([$ids[0], $ids[1]], array_map(static fn ($p) => $p['id'], $dropped['body']['data']['products']));
    }

    public function testCompareMissingValueIsNullNotDifferentFromItself(): void
    {
        $r = $this->get2('/api/v1/products/compare?ids=' . $this->lap[0] . ',' . $this->lap[7]); // lap[7] has no ram
        $rows = array_column($r['body']['data']['rows'], null, 'key');
        $this->assertNull($rows['ram_gb']['values'][1]);
        $this->assertTrue($rows['ram_gb']['different']);
    }

    public function testRelatedExcludesSelfAndStaysInCategory(): void
    {
        $slug = \Config\Database::connect()->table('products')->where('id', $this->lap[0])->get()->getRow()->slug;
        $r = $this->get2("/api/v1/products/{$slug}/related?limit=4");
        $this->assertSame(200, $r['status']);
        $this->assertNotEmpty($r['body']['data']);
        $this->assertLessThanOrEqual(4, count($r['body']['data']));
        $this->assertNotContains($this->lap[0], $this->ids($r));
        foreach ($r['body']['data'] as $p) {
            $this->assertSame('laptop', $p['type']);
        }
        $this->assertSame(404, $this->get2('/api/v1/products/no-such-product/related')['status']);
    }

    public function testSuggestionsArabicCappedAndValidated(): void
    {
        $lat = $this->get2('/api/v1/search/suggestions?q=Dell');
        $this->assertSame(200, $lat['status']);
        $this->assertNotEmpty($lat['body']['data']['products']);
        $this->assertLessThanOrEqual(6, count($lat['body']['data']['products']));
        $ar = $this->get2('/api/v1/search/suggestions?q=' . rawurlencode('دِيل'));
        $this->assertSame($lat['body']['data']['products'], $ar['body']['data']['products']);
        $this->assertSame(422, $this->get2('/api/v1/search/suggestions?q=a')['status']);
        $this->assertSame(422, $this->get2('/api/v1/search/suggestions')['status']);
        $this->assertStringContainsString('max-age=60', $lat['res']->getHeaderLine('Cache-Control'));
    }

    // ---------------------------------------------------------------- cache headers

    public function testEtagGives304WithRequestIdAndCorsHeaders(): void
    {
        $url = '/api/v1/products/facets?category=laptops';
        $a = $this->get2($url);
        $etag = $a['res']->getHeaderLine('ETag');
        $this->assertStringStartsWith('W/"', $etag);
        $this->assertSame('public, max-age=60, stale-while-revalidate=120', $a['res']->getHeaderLine('Cache-Control'));
        $b = $this->get2($url, ['If-None-Match' => $etag, 'Origin' => 'http://localhost:5173']);
        $this->assertSame(304, $b['status']);
        $this->assertSame('', $b['raw']);
        $this->assertNotSame('', $b['res']->getHeaderLine('X-Request-Id'));
        $this->assertSame($etag, $b['res']->getHeaderLine('ETag'));
        $this->assertStringContainsString('Origin', $b['res']->getHeaderLine('Vary'), 'Origin stays in Vary on a 304');
        $this->assertSame('http://localhost:5173', $b['res']->getHeaderLine('Access-Control-Allow-Origin'), 'CORS decoration kept on 304');
        $this->assertStringContainsString('ETag', $b['res']->getHeaderLine('Access-Control-Expose-Headers'));
        $this->assertStringContainsString('Accept-Language', $b['res']->getHeaderLine('Vary'));
        $c = $this->get2($url, ['If-None-Match' => 'W/"other"']);
        $this->assertSame(200, $c['status']);
    }

    // ---------------------------------------------------------------- leaks + queries

    public function testNoPrivateFieldLeakOnNewEndpoints(): void
    {
        $slug = \Config\Database::connect()->table('products')->where('id', $this->lap[0])->get()->getRow()->slug;
        $urls = [
            '/api/v1/products/facets?category=laptops',
            '/api/v1/products?limit=50',
            '/api/v1/products?category=laptops&spec[ram_gb]=8&limit=5',
            '/api/v1/products/compare?ids=' . $this->lap[0] . ',' . $this->lap[1],
            "/api/v1/products/{$slug}/related",
            '/api/v1/search/suggestions?q=Dell',
            '/api/v1/products?q=' . self::SENTINEL,
            '/api/v1/search/suggestions?q=' . rawurlencode(self::SENTINEL),
        ];
        foreach ($urls as $u) {
            $r = $this->get2($u);
            $this->assertContains($r['status'], [200, 422], $u);
            foreach (['price_aed', 'private_notes', 'serial_number', 'search_text', 'spec_data', 'cost', self::SENTINEL, 'deleted_at'] as $needle) {
                $this->assertStringNotContainsString($needle, $r['raw'], "{$needle} leaked by {$u}");
            }
        }
        $q = $this->get2('/api/v1/products?q=' . self::SENTINEL);
        $this->assertSame([], $q['body']['data'] ?? [], 'private values are not searchable');
        $priv = \Config\Database::connect()->table('spec_fields')->select('key')->where('is_private', 1)->get(1)->getRow();
        if ($priv) {
            $this->assertSame(422, $this->get2('/api/v1/products?spec[' . $priv->key . ']=1')['status'], 'private fields are not filterable');
            $this->assertSame(0, \Config\Database::connect()->table('spec_index')->where('field_key', $priv->key)->countAllResults());
        }
    }

    public function testQueryCountDoesNotGrowWithPageSize(): void
    {
        $count = function (string $url): int {
            $n = 0;
            Events::on('DBQuery', static function () use (&$n) {
                $n++;
            });
            $this->get2($url);
            return $n;
        };
        $this->get2('/api/v1/products?limit=2'); // warm schema/settings caches
        $small = $count('/api/v1/products?category=laptops&spec[ram_gb]=8&limit=1');
        $big = $count('/api/v1/products?category=laptops&spec[ram_gb]=8&limit=8');
        $this->assertLessThanOrEqual($small + 1, $big, "list queries grew with page size ({$small} -> {$big})");
        $f1 = $count('/api/v1/products/facets?category=laptops');
        $this->assertLessThanOrEqual(12, $f1, 'facets are aggregate queries, not per-product loops');
        $c = $count('/api/v1/products/compare?ids=' . implode(',', array_slice($this->lap, 0, 3)));
        $this->assertLessThanOrEqual(12, $c);
    }

    public function testReindexIsIdempotentAndSoftDeletedAreNotCounted(): void
    {
        $db = \Config\Database::connect();
        $before = $db->table('spec_index')->countAllResults();
        (new CatalogIndexService())->rebuildAll(3);
        $this->assertSame($before, $db->table('spec_index')->countAllResults());
        $db->table('products')->where('id', $this->lap[3])->update(['deleted_at' => '2026-02-01 00:00:00']);
        $r = $this->get2('/api/v1/products/facets?category=laptops&spec[ram_gb]=16');
        $this->assertSame(2, $r['body']['data']['total']);
    }

    public function testCredentialedRequestsGetPrivateCacheControl(): void
    {
        $r = $this->get2('/api/v1/products/facets?category=laptops', ['Authorization' => 'Bearer not-a-real-token']);
        $cc = $r['res']->getHeaderLine('Cache-Control');
        $this->assertStringNotContainsString('public', $cc);
        $this->assertStringContainsString('no-', $cc);
    }

    public function testSuggestionsBrandsAreNormalisedActiveOnlyAndNullIndexRowsStillMatch(): void
    {
        $db = \Config\Database::connect();
        \App\Services\CatalogService::purgeSuggestionCache(0);
        $r = $this->get2('/api/v1/search/suggestions?q=' . rawurlencode('ديل'));
        $this->assertContains('Dell', array_column($r['body']['data']['brands'], 'name'), 'Arabic spelling finds the Latin brand');
        $db->table('brands')->where('name', 'Dell')->update(['is_active' => 0]);
        \App\Services\CatalogService::purgeSuggestionCache(0);
        $r = $this->get2('/api/v1/search/suggestions?q=Dell');
        $this->assertNotContains('Dell', array_column($r['body']['data']['brands'], 'name'), 'inactive brands are never suggested');
        $db->table('products')->where('id', $this->lap[0])->update(['search_text' => null, 'name' => 'Zebrafish NullIndex']);
        $r = $this->get2('/api/v1/search/suggestions?q=Zebrafish');
        $this->assertSame([$this->lap[0]], array_column($r['body']['data']['products'], 'id'), 'rows awaiting reindex are found by name');
    }

    public function testEmptySuggestionsAreNotCachedAndOldCacheFilesArePurged(): void
    {
        $this->get2('/api/v1/search/suggestions?q=qqzzxx');
        $this->assertNull(cache('sugg_' . md5(\App\Libraries\ArabicSearch::normalize('qqzzxx'))));
        $dir = rtrim((string) (config('Cache')->storePath ?? WRITEPATH . 'cache'), '/');
        $f = $dir . '/sugg_old_test';
        file_put_contents($f, 'x');
        touch($f, time() - 7200);
        $this->assertGreaterThanOrEqual(1, \App\Services\CatalogService::purgeSuggestionCache(3600));
        $this->assertFileDoesNotExist($f);
    }

    public function testPriceTiesAndDeactivatedCursorRowStayStable(): void
    {
        $db = \Config\Database::connect();
        $db->table('products')->whereIn('id', $this->lap)->update(['price_aed' => 1000]); // 8 rows tied on price
        $all = $this->ids($this->get2('/api/v1/products?sort=price_asc&per_page=50'));
        $walk = [];
        $cursor = null;
        $first = true;
        do {
            $r = $this->get2('/api/v1/products?sort=price_asc&limit=3' . ($cursor ? '&cursor=' . rawurlencode($cursor) : ''));
            $this->assertSame(200, $r['status']);
            $walk = array_merge($walk, $this->ids($r));
            if ($first) {
                // the row the cursor points at disappears from the shop between two pages
                $db->table('products')->where('id', end($walk))->update(['is_active' => 0]);
                $first = false;
            }
            $cursor = $r['body']['meta']['next_cursor'];
        } while ($cursor !== null && count($walk) < 60);
        $this->assertSame(count($walk), count(array_unique($walk)), 'no repeats');
        $rest = array_values(array_diff($all, [$walk[2]]));
        $this->assertSame($rest, array_values(array_diff($walk, [$walk[2]])), 'tied prices page in a stable id order and nothing else is skipped');
    }

    public function testCatalogRoutesAreThrottled(): void
    {
        foreach (['api/v1/search/suggestions', 'api/v1/products/facets', 'api/v1/products/compare'] as $uri) {
            $opts = service('routes')->getRoutesOptions($uri);
            $this->assertStringContainsString('throttle', json_encode($opts), "{$uri} must be throttled");
        }
    }

    public function testOldClientParamsAndTypeValidation(): void
    {
        $this->assertSame(422, $this->get2('/api/v1/products?type=bogus')['status']);
        $this->assertArrayHasKey('type', $this->get2('/api/v1/products?type=bogus')['body']['error']['fields']);
        $this->assertSame(200, $this->get2('/api/v1/products?type=all')['status'], 'legacy "all" means no filter');
        $this->assertSame(200, $this->get2('/api/v1/products?type=laptop')['status']);
        $this->assertSame(200, $this->get2('/api/v1/products?type=' . $this->chargerKey)['status']);
        $s = $this->get2('/api/v1/products?search=Dell&per_page=50');
        $this->assertNotEmpty($s['body']['data'], 'the web header sends `search`');
        $numeric = $this->get2('/api/v1/products?category=1&spec[ram_gb]=16&per_page=50');
        $this->assertSame(200, $numeric['status'], 'numeric category resolves for spec validation');
        $this->assertCount(3, $numeric['body']['data']);
    }

    public function testCompareFlagsDifferingCustomOtherValues(): void
    {
        $db = \Config\Database::connect();
        $db->table('products')->where('id', $this->lap[0])->update(['spec_data' => json_encode(['cpu_family' => 'other', 'cpu_family_other' => 'Ryzen 5'])]);
        $db->table('products')->where('id', $this->lap[1])->update(['spec_data' => json_encode(['cpu_family' => 'other', 'cpu_family_other' => 'Ryzen 7'])]);
        $r = $this->get2('/api/v1/products/compare?ids=' . $this->lap[0] . ',' . $this->lap[1]);
        $rows = array_column($r['body']['data']['rows'], null, 'key');
        $this->assertSame(['Ryzen 5', 'Ryzen 7'], $rows['cpu_family']['values']);
        $this->assertTrue($rows['cpu_family']['different']);
    }
}
