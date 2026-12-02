<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Services\HostingBudgetService;
use App\Services\SlowRequestStats;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Round C.6: cheap per-route slow-request stats (no DB on the hot path) shown read-only in the hosting status.
 *
 * @internal
 */
final class SlowRequestStatsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $file = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = SlowRequestStats::path();
        @unlink($this->file);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    public function testOnlyRequestsOver800msAreRecorded(): void
    {
        SlowRequestStats::record('GET products', 799.0);
        SlowRequestStats::record('GET products', 800.0);
        $this->assertFileDoesNotExist($this->file, 'fast requests cost nothing');
        SlowRequestStats::record('GET products', 1200.4);
        SlowRequestStats::record('GET products', 900.0);
        $s = SlowRequestStats::read();
        $r = $s['routes']['GET products'];
        $this->assertSame(2, $r['count']);
        $this->assertSame(2100.4, $r['total_ms']);
        $this->assertSame(1200.4, $r['max_ms']);
        $this->assertSame(1050.2, $r['avg_ms']);
    }

    public function testKeepsOnlyTheTwentySlowest(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            SlowRequestStats::record('GET r' . $i, 800 + $i);
        }
        $s = SlowRequestStats::read();
        $this->assertCount(20, $s['slowest']);
        $this->assertSame(830.0, $s['slowest'][0]['ms']);
        $this->assertSame(811.0, $s['slowest'][19]['ms']);
        $this->assertLessThanOrEqual(SlowRequestStats::MAX_ROUTES, count($s['routes']));
    }

    public function testFilterRecordsASlowRealRequestByRouteTemplate(): void
    {
        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 1.5;
        try {
            $this->get('/api/v1/products/some-slug-123')->response();
        } finally {
            unset($_SERVER['REQUEST_TIME_FLOAT']);
        }
        $s = SlowRequestStats::read();
        $keys = array_keys($s['routes']);
        $this->assertNotSame([], $keys);
        $this->assertStringNotContainsString('some-slug-123', implode(' ', $keys), 'route template, not the raw slug');
    }

    public function testNoDatabaseQueriesOnTheHotPath(): void
    {
        $q = 0;
        \CodeIgniter\Events\Events::on('DBQuery', static function () use (&$q): void {
            $q++;
        });
        SlowRequestStats::record('GET x', 2000.0);
        $this->assertSame(0, $q);
    }

    public function testExposedInAdminHostingStatus(): void
    {
        SlowRequestStats::record('GET products', 1500.0);
        $st = (new HostingBudgetService())->status();
        $this->assertSame(1500.0, $st['slow_requests']['routes']['GET products']['max_ms']);
        $this->assertCount(1, $st['slow_requests']['slowest']);
    }
}
