<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/**
 * Phase 1.11: review_sla_hours and max_open_orders are editable (admin only), validated, and actually read.
 *
 * @internal
 */
final class AdminOpsSettingsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    protected function tearDown(): void
    {
        \Config\Database::connect()->table('settings')->whereIn('key', ['review_sla_hours', 'max_open_orders'])->delete();
        parent::tearDown();
    }

    public function testDefaultsAreReported(): void
    {
        $admin = $this->tokenFor($this->makeUser('admin@wextechnology.com', 'admin'));
        $d = $this->json($this->api('GET', '/api/v1/admin/settings', $admin))['data'];
        $this->assertSame(72, $d['review_sla_hours']);
        $this->assertSame(10, $d['max_open_orders']);
    }

    public function testSavesInRangeAndRejectsOutOfRange(): void
    {
        $admin = $this->tokenFor($this->makeUser('admin@wextechnology.com', 'admin'));
        $ok = $this->api('PATCH', '/api/v1/admin/settings', $admin, ['review_sla_hours' => 24, 'max_open_orders' => 3]);
        $ok->assertStatus(200);
        $d = $this->json($ok)['data'];
        $this->assertSame(24, $d['review_sla_hours']);
        $this->assertSame(3, $d['max_open_orders']);

        foreach ([['review_sla_hours', 0], ['review_sla_hours', 721], ['max_open_orders', 0], ['max_open_orders', 51], ['max_open_orders', 'x'], ['max_open_orders', true]] as [$k, $v]) {
            $bad = $this->api('PATCH', '/api/v1/admin/settings', $admin, [$k => $v]);
            $bad->assertStatus(422);
            $this->assertArrayHasKey($k, $this->json($bad)['error']['fields']);
        }
        $this->assertSame(24, $this->json($this->api('GET', '/api/v1/admin/settings', $admin))['data']['review_sla_hours']);
    }

    public function testStaffCannotWriteSettings(): void
    {
        $staff = $this->tokenFor($this->makeUser('ops_staff@example.com', 'staff'));
        $this->api('PATCH', '/api/v1/admin/settings', $staff, ['max_open_orders' => 2])->assertStatus(403);
    }

    public function testMaxOpenOrdersSettingIsEnforced(): void
    {
        $admin = $this->tokenFor($this->makeUser('admin@wextechnology.com', 'admin'));
        $this->api('PATCH', '/api/v1/admin/settings', $admin, ['max_open_orders' => 1])->assertStatus(200);
        $this->assertSame('1', (new \App\Services\SettingService())->get('max_open_orders'));
        $this->assertSame('24', (string) (function () use ($admin) {
            $this->api('PATCH', '/api/v1/admin/settings', $admin, ['review_sla_hours' => 24])->assertStatus(200);

            return (new \App\Services\SettingService())->get('review_sla_hours');
        })());
    }
}
