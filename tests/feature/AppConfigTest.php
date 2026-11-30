<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/** GET /app-config shape, defaults, cache headers, no secrets; admin editing and validation. @internal */
final class AppConfigTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $admin = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->tokenFor((new \App\Models\UserModel())->where('role', 'admin')->first());
        \Config\Database::connect()->table('settings')->whereIn('key', [
            'min_supported_version', 'latest_version', 'maintenance_enabled', 'maintenance_message_ar',
            'store_hours', 'feature_flags', 'policy_url_privacy', 'policy_url_terms', 'policy_url_returns',
        ])->delete();
    }

    public function testShapeAndDefaults(): void
    {
        $r = $this->api('GET', '/api/v1/app-config');
        $r->assertStatus(200);
        $d = $this->json($r)['data'];
        foreach (['min_supported_version', 'latest_version', 'maintenance', 'store_hours', 'whatsapp_number', 'price_lock_hours', 'feature_flags', 'policy_urls'] as $k) {
            $this->assertArrayHasKey($k, $d, $k);
        }
        $this->assertSame('1.0.0', $d['min_supported_version']);
        $this->assertFalse($d['maintenance']['enabled']);
        $this->assertNotSame('', $d['maintenance']['message_ar']);
        $this->assertSame(['wishlist' => true, 'alerts' => true, 'coupons' => true, 'compare' => true, 'reorder' => true], $d['feature_flags']);
        $this->assertSame(['privacy', 'terms', 'returns'], array_keys($d['policy_urls']));
        $this->assertIsInt($d['price_lock_hours']);
        $this->assertMatchesRegularExpression('/\A\d*\z/', $d['whatsapp_number']);
        $this->assertStringContainsString('public', $r->response()->getHeaderLine('Cache-Control'));
        $this->assertNotSame('', $r->response()->getHeaderLine('ETag'));
    }

    public function testNoSecretsLeak(): void
    {
        $body = strtolower((string) $this->api('GET', '/api/v1/app-config')->getJSON());
        foreach (['bank_account', 'exchange_rate', 'rate_sdg', 'aed', 'reviewer', 'password', 'secret', 'token', 'cron'] as $w) {
            $this->assertStringNotContainsString($w, $body, $w);
        }
    }

    public function testConditionalGetReturns304(): void
    {
        $etag = $this->api('GET', '/api/v1/app-config')->response()->getHeaderLine('ETag');
        $this->api('GET', '/api/v1/app-config', null, null, ['If-None-Match' => $etag])->assertStatus(304);
    }

    public function testAdminCanEditAndPublicReflectsIt(): void
    {
        $r = $this->api('PATCH', '/api/v1/admin/settings', $this->admin, [
            'min_supported_version' => '1.2.0', 'latest_version' => '1.4.1',
            'maintenance_enabled' => true, 'maintenance_message_ar' => '<b>صيانة</b> قصيرة',
            'store_hours' => ['1' => ['open' => '09:00', 'close' => '21:00'], '5' => null],
            'feature_flags' => ['coupons' => false], 'policy_url_terms' => '/terms-new',
        ]);
        $r->assertStatus(200);
        $d = $this->json($this->api('GET', '/api/v1/app-config'))['data'];
        $this->assertSame('1.2.0', $d['min_supported_version']);
        $this->assertSame('1.4.1', $d['latest_version']);
        $this->assertTrue($d['maintenance']['enabled']);
        $this->assertSame('صيانة قصيرة', $d['maintenance']['message_ar']);
        $this->assertSame(['open' => '09:00', 'close' => '21:00'], $d['store_hours']['1']);
        $this->assertNull($d['store_hours']['5']);
        $this->assertFalse($d['feature_flags']['coupons']);
        $this->assertTrue($d['feature_flags']['wishlist']);
        $this->assertSame('/terms-new', $d['policy_urls']['terms']);
    }

    public function testAdminValidation(): void
    {
        $r = $this->api('PATCH', '/api/v1/admin/settings', $this->admin, [
            'min_supported_version' => 'abc', 'store_hours' => ['9' => null], 'feature_flags' => ['hack' => true],
            'policy_url_privacy' => 'javascript:alert(1)',
        ]);
        $r->assertStatus(422);
        $f = $this->json($r)['error']['fields'];
        foreach (['min_supported_version', 'store_hours', 'feature_flags', 'policy_url_privacy'] as $k) {
            $this->assertArrayHasKey($k, $f, $k);
        }
        $o = $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['min_supported_version' => '2.0.0', 'latest_version' => '1.0.0']);
        $o->assertStatus(422);
    }

    public function testCustomerCannotEditSettings(): void
    {
        $c = $this->tokenFor($this->makeUser('cfg_c@example.com'));
        $this->api('PATCH', '/api/v1/admin/settings', $c, ['latest_version' => '9.9.9'])->assertStatus(403);
    }
}
