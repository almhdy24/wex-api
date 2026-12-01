<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/** Unset policy texts are served empty (no invented policy as fact); owner values are served as set. @internal */
final class PolicyDefaultsEmptyTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private const KEYS = ['policy_return', 'delivery_notes', 'policy_pickup', 'returns_note', 'extra_delivery_note', 'policy_inspection', 'policy_inspection_title', 'inspection_note'];

    protected function setUp(): void
    {
        parent::setUp();
        \Config\Database::connect()->table('settings')->whereIn('key', self::KEYS)->delete();
    }

    public function testPublicSettingsEmptyWhenUnset(): void
    {
        $d = $this->json($this->api('GET', '/api/v1/shop'))['data'];
        foreach (['delivery_notes', 'policy_pickup', 'policy_inspection', 'policy_inspection_title'] as $k) {
            $this->assertSame('', (string) ($d[$k] ?? ''), $k);
        }
    }

    public function testReturnPolicyDefaultsToTheOwnerWording(): void
    {
        $d = $this->json($this->api('GET', '/api/v1/shop'))['data'];
        $this->assertSame(\App\Services\SettingService::DEFAULT_RETURN_POLICY, $d['policy_return']);
        $this->assertSame(\App\Services\SettingService::DEFAULT_RETURN_POLICY, $d['returns_note']);
        $this->assertStringContainsString('لا يوجد إرجاع بعد الاستلام', $d['policy_return']);
        $this->assertDoesNotMatchRegularExpression('/خلال\s*\d+\s*(يوم|أيام)/u', $d['policy_return']);
    }

    public function testAdminSettingsEmptyWhenUnset(): void
    {
        $admin = $this->tokenFor((new \App\Models\UserModel())->where('role', 'admin')->first());
        $d = $this->json($this->api('GET', '/api/v1/admin/settings', $admin))['data'];
        foreach (['delivery_notes', 'policy_pickup', 'policy_inspection', 'policy_inspection_title'] as $k) {
            $this->assertSame('', (string) ($d[$k] ?? ''), $k);
        }
    }

    public function testOwnerValueIsServed(): void
    {
        $admin = $this->tokenFor((new \App\Models\UserModel())->where('role', 'admin')->first());
        $this->api('PATCH', '/api/v1/admin/settings', $admin, ['policy_return' => 'نص المالك'])->assertStatus(200);
        $this->assertSame('نص المالك', $this->json($this->api('GET', '/api/v1/shop'))['data']['policy_return']);
    }
}
