<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Services\CronRunner;
use App\Services\SettingService;
use App\Services\SnapshotService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Libraries\LeakScanner;

/**
 * Round C.6: static JSON snapshots (served by Apache without PHP) for the app/web fallback on a flaky host.
 *
 * @internal
 */
final class SnapshotsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = WRITEPATH . 'cache/snap_test_' . bin2hex(random_bytes(4));
        SnapshotService::clearDirty();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{*,.[!.]*}', GLOB_BRACE) ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        SnapshotService::clearDirty();
        @unlink(WRITEPATH . 'cron_state.json');
        parent::tearDown();
    }

    private function svc(?int $now = null): SnapshotService
    {
        return new SnapshotService($this->dir, $now === null ? null : static fn (): int => $now);
    }

    private function read(string $name): array
    {
        $raw = (string) file_get_contents($this->dir . '/' . $name . '.json');
        $j   = json_decode($raw, true);
        $this->assertIsArray($j, $name . ' must be valid JSON');

        return $j;
    }

    private function live(string $path): array
    {
        $r = $this->get($path);
        $r->assertStatus(200);

        return json_decode((string) $r->response()->getBody(), true);
    }

    public function testBuildWritesValidFilesWithSnapshotMetaOutsideData(): void
    {
        $this->svc()->buildAll();
        foreach (SnapshotService::NAMES as $n) {
            $j = $this->read($n);
            $this->assertTrue($j['success']);
            $this->assertSame(1, $j['snapshot']['version']);
            $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d/', $j['snapshot']['generated_at']);
            $this->assertArrayNotHasKey('snapshot', (array) $j['data']);
        }
        $this->assertSame([], glob($this->dir . '/*.tmp*') ?: [], 'no temp file is left behind');
    }

    public function testContentsEqualTheLiveEndpoints(): void
    {
        $this->svc()->buildAll();
        $this->assertSame($this->live('/api/v1/categories')['data'], $this->read('categories')['data']);
        $this->assertSame($this->live('/api/v1/brands')['data'], $this->read('brands')['data']);
        $this->assertSame($this->live('/api/v1/shop')['data'], $this->read('shop')['data']);
        $live = $this->live('/api/v1/products?limit=12');
        $top  = $this->read('products-top');
        $this->assertSame($live['data'], $top['data']);
        $this->assertSame($live['meta'], $top['meta']);
        $this->assertLessThanOrEqual(12, count($top['data']));
        $home = $this->read('home');
        $this->assertSame($this->live('/api/v1/home-sections')['data'], $home['data']);
        $this->assertArrayNotHasKey('hero_slides', $home);
        $this->assertSame($this->live('/api/v1/promotions')['data'], $home['promotions']);
    }

    public function testNothingPrivateOrReferenceCurrencyInAnySnapshot(): void
    {
        $this->svc()->buildAll();
        foreach (SnapshotService::NAMES as $n) {
            $raw = (string) file_get_contents($this->dir . '/' . $n . '.json');
            $payload = json_decode($raw, true);
            $hits = $n === 'shop' ? LeakScanner::findInShop($payload) : LeakScanner::find($payload);
            $this->assertSame([], $hits, $n . ' leaks a key');
            $this->assertDoesNotMatchRegularExpression('/aed|درهم/iu', $raw, $n);
            $this->assertStringNotContainsString('bank', strtolower($raw), $n);
        }
    }

    public function testSizeCapIsEnforced(): void
    {
        $this->svc()->buildAll();
        foreach (SnapshotService::NAMES as $n) {
            $this->assertLessThanOrEqual(SnapshotService::MAX_BYTES, filesize($this->dir . '/' . $n . '.json'));
        }
        $this->assertSame(200 * 1024, SnapshotService::MAX_BYTES);
        $big = new class ($this->dir) extends SnapshotService {
            public function __construct(string $d)
            {
                parent::__construct($d);
            }

            protected function payload(string $name): array
            {
                return ['success' => true, 'message' => '', 'data' => [str_repeat('x', 300000)], 'errors' => null, 'meta' => null];
            }
        };
        $this->assertFalse($big->build('categories'), 'an oversized snapshot is refused');
    }

    public function testOversizedBuildKeepsThePreviousGoodFile(): void
    {
        $this->svc()->build('brands');
        $before = (string) file_get_contents($this->dir . '/brands.json');
        $big = new class ($this->dir) extends SnapshotService {
            public function __construct(string $d)
            {
                parent::__construct($d);
            }

            protected function payload(string $name): array
            {
                return ['success' => true, 'message' => '', 'data' => [str_repeat('x', 300000)], 'errors' => null, 'meta' => null];
            }
        };
        $big->build('brands');
        $this->assertSame($before, (string) file_get_contents($this->dir . '/brands.json'));
    }

    public function testDirtyFlagAndFiveMinuteAge(): void
    {
        $t = 1_800_000_000;
        $this->assertSame(SnapshotService::NAMES, array_keys($this->svc($t)->rebuildDue()), 'first run builds everything');
        $this->assertSame([], $this->svc($t + 10)->rebuildDue(), 'fresh and clean: nothing to do');
        $this->assertSame([], $this->svc($t + 299)->rebuildDue());
        $this->assertCount(count(SnapshotService::NAMES), $this->svc($t + 301)->rebuildDue(), 'older than 5 minutes');
        // dirty: rebuilt even though fresh (after the 60 s floor), flag cleared
        SnapshotService::markDirty();
        $this->assertSame([], $this->svc($t + 301 + 20)->rebuildDue(), 'dirty but built 20 s ago: wait for the floor');
        $this->assertCount(count(SnapshotService::NAMES), $this->svc($t + 301 + 70)->rebuildDue());
        $this->assertFalse(SnapshotService::isDirty());
    }

    public function testCatalogPromotionAndSettingChangesMarkDirty(): void
    {
        SnapshotService::clearDirty();
        (new SettingService())->set('shop_name', 'متجر اختبار');
        $this->assertTrue(SnapshotService::isDirty(), 'settings save');
        SnapshotService::clearDirty();
        \Config\Database::connect()->table('products')->where('id', 1)->update(['stock_quantity' => 7]);
        (new \App\Models\ProductModel())->update(1, ['stock_quantity' => 8]);
        $this->assertTrue(SnapshotService::isDirty(), 'product save');
        SnapshotService::clearDirty();
        (new \App\Services\CatalogIndexService())->reindexProducts([1]);
        $this->assertTrue(SnapshotService::isDirty(), 'catalog reindex');
        SnapshotService::clearDirty();
        $first = (new \App\Models\PromotionModel())->asArray()->first();
        if ($first !== null) {
            (new \App\Models\PromotionModel())->update((int) $first['id'], ['title' => 'x']);
            $this->assertTrue(SnapshotService::isDirty(), 'promotion save');
        }
        SnapshotService::clearDirty();
        (new \App\Models\CategoryModel())->update(1, ['sort_order' => 3]);
        $this->assertTrue(SnapshotService::isDirty(), 'category save');
    }

    public function testCronTaskRebuildsOnlyWhenDue(): void
    {
        $calls = 0;
        $runner = new CronRunner(['snapshots:build' => static function () use (&$calls) {
            $calls++;

            return 0;
        }]);
        $runner->run(5.0);
        $this->assertSame(1, $calls, 'the task is part of every tick (the service itself decides)');
        $real = (new \ReflectionClass(CronRunner::class))->newInstance();
        $tasks = (new \ReflectionProperty($real, 'tasks'))->getValue($real);
        $this->assertArrayHasKey('snapshots:build', $tasks);
    }

    public function testSparkCommandExists(): void
    {
        $this->assertFileExists(APPPATH . 'Commands/SnapshotsBuild.php');
        $this->assertStringContainsString("'snapshots:build'", (string) file_get_contents(APPPATH . 'Commands/SnapshotsBuild.php'));
    }

    public function testHtaccessServesSnapshotsStaticallyWithTheRightHeaders(): void
    {
        $root = (string) file_get_contents(ROOTPATH . 'deploy/heliohost/root.htaccess');
        $this->assertMatchesRegularExpression('#RewriteCond %\{REQUEST_URI\} !\^/\(\?:maintenance\\\\\.html\|favicon#', $root);
        $this->assertStringContainsString('snapshots', $root);
        $dirRules = (string) file_get_contents(ROOTPATH . 'deploy/heliohost/snapshots/.htaccess');
        $this->assertStringContainsString('Options -Indexes', $dirRules);
        $this->assertStringContainsString('application/json; charset=utf-8', $dirRules);
        $this->assertStringContainsString('public, max-age=60, stale-while-revalidate=300, stale-if-error=86400', $dirRules);
        $this->assertStringContainsString('Access-Control-Allow-Origin', $dirRules);
        $this->assertStringContainsString('RemoveHandler', $dirRules);
        $dev = (string) file_get_contents(ROOTPATH . 'public/snapshots/.htaccess');
        $this->assertStringContainsString('stale-if-error=86400', $dev);
    }
}
