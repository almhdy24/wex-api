<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Events\Events;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/** @internal */
final class HealthTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace = 'App';
    protected $refresh   = false;

    public function testHealthIs204WithEmptyBodyAndNoAuth(): void
    {
        $r = $this->get('/api/v1/health');
        $r->assertStatus(204);
        $this->assertSame('', (string) $r->response()->getBody());
        $this->assertStringContainsString('no-store', $r->response()->getHeaderLine('Cache-Control'));
        // A bogus token is not an error either: the probe never looks at credentials.
        $this->withHeaders(['Authorization' => 'Bearer junk'])->get('/api/v1/health')->assertStatus(204);
    }

    public function testHealthTouchesNoDatabase(): void
    {
        $queries = 0;
        Events::on('DBQuery', static function () use (&$queries): void {
            $queries++;
        });
        $this->get('/api/v1/health')->assertStatus(204);
        $this->assertSame(0, $queries, 'the probe must not run any SQL');
    }

    public function testHealthIsThrottledSanely(): void
    {
        $routes = (string) file_get_contents(APPPATH . 'Config/Routes.php');
        $this->assertMatchesRegularExpression("#'health',\s*'HealthController::live',\s*\['filter' => 'throttle:(\d+),(\d+),health_live'\]#", $routes);
        preg_match("#'health',\s*'HealthController::live',\s*\['filter' => 'throttle:(\d+),(\d+)#", $routes, $m);
        $perMinute = (int) $m[1] * 60 / (int) $m[2];
        $this->assertGreaterThanOrEqual(30, $perMinute, 'a polling app must not be throttled');
        $this->assertLessThanOrEqual(600, $perMinute, 'but it is still bounded');
    }

    public function testStatusKeepsTheMinimalUncachedJson(): void
    {
        $r = $this->get('/api/v1/health/status');
        $r->assertStatus(200);
        $this->assertSame(['status' => 'ok'], json_decode($r->getJSON(), true));
        $this->assertStringContainsString('no-store', $r->response()->getHeaderLine('Cache-Control'));
        $this->assertStringNotContainsStringIgnoringCase(ENVIRONMENT, (string) $r->getJSON());
    }
}
