<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Services\SettingService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Round C.6: maintenance answers 503 + Retry-After + the JSON error contract (code SERVICE_UNAVAILABLE), /health is
 * 503 during maintenance, 429 carries Retry-After.
 *
 * @internal
 */
final class MaintenanceContractTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private const MSG = 'الخادم في صيانة قصيرة. جارٍ إعادة المحاولة تلقائيًا.';

    protected function tearDown(): void
    {
        @unlink(FCPATH . '.maintenance');
        (new SettingService())->set('maintenance_enabled', '0');
        \App\Libraries\Maintenance::syncFlag(false);
        parent::tearDown();
    }

    private function assertMaintenance($r): void
    {
        $r->assertStatus(503);
        $this->assertSame('60', $r->response()->getHeaderLine('Retry-After'));
        $this->assertStringContainsString('application/json', $r->response()->getHeaderLine('Content-Type'));
        $j = json_decode((string) $r->response()->getBody(), true);
        $this->assertSame('SERVICE_UNAVAILABLE', $j['error']['code']);
        $this->assertSame(self::MSG, $j['error']['message']);
        $this->assertArrayHasKey('fields', $j['error']);
        $this->assertNotEmpty($j['error']['request_id']);
    }

    public function testMaintenanceFileGives503Contract(): void
    {
        touch(FCPATH . '.maintenance');
        $this->assertMaintenance($this->get('/api/v1/products'));
        $this->assertMaintenance($this->get('/api/v1/shop'));
    }

    public function testMaintenanceSettingGives503Contract(): void
    {
        (new SettingService())->set('maintenance_enabled', '1');
        $this->assertMaintenance($this->get('/api/v1/categories'));
    }

    public function testHealthIs204WhenHealthyAnd503DuringMaintenance(): void
    {
        $this->get('/api/v1/health')->assertStatus(204);
        touch(FCPATH . '.maintenance');
        $r = $this->get('/api/v1/health');
        $r->assertStatus(503);
        $this->assertSame('60', $r->response()->getHeaderLine('Retry-After'));
        $this->assertStringContainsString('no-store', $r->response()->getHeaderLine('Cache-Control'));
    }

    public function testOwnerCanStillReachAdminAuthAndAppConfig(): void
    {
        touch(FCPATH . '.maintenance');
        $this->assertNotSame(503, $this->get('/api/v1/app-config')->response()->getStatusCode());
        $this->assertNotSame(503, $this->get('/api/v1/admin/dashboard')->response()->getStatusCode());
        $this->assertNotSame(503, $this->post('/api/v1/auth/email/request', [])->response()->getStatusCode());
    }

    public function testBackOnceMaintenanceIsOff(): void
    {
        touch(FCPATH . '.maintenance');
        $this->get('/api/v1/health')->assertStatus(503);
        @unlink(FCPATH . '.maintenance');
        $this->get('/api/v1/health')->assertStatus(204);
        (new SettingService())->set('maintenance_enabled', '1');
        $this->get('/api/v1/health')->assertStatus(503);
        (new SettingService())->set('maintenance_enabled', '0');
        $this->get('/api/v1/health')->assertStatus(204);
    }

    public function testThrottle429CarriesRetryAfterSeconds(): void
    {
        $r = \App\Filters\ThrottleFilter::tooMany(service('response'), 37);
        $this->assertSame(429, $r->getStatusCode());
        $this->assertSame('37', $r->getHeaderLine('Retry-After'));
        $this->assertSame('RATE_LIMITED', json_decode((string) $r->getBody(), true)['error']['code']);
        $this->assertSame('60', \App\Filters\ThrottleFilter::tooMany(service('response'), 0)->getHeaderLine('Retry-After'), 'never 0');
        $src = (string) file_get_contents(APPPATH . 'Filters/ThrottleFilter.php');
        $this->assertStringContainsString('tooMany(Services::response(), $throttler->getTokenTime())', $src);
    }

    public function testApacheLeavesApiAndSnapshotsToPhpDuringMaintenance(): void
    {
        $root = (string) file_get_contents(ROOTPATH . 'deploy/heliohost/root.htaccess');
        $this->assertStringContainsString('RewriteCond %{REQUEST_URI} !^/api/', $root);
    }
}
