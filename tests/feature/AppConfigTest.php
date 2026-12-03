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

    protected function tearDown(): void
    {
        // testAdminCanEditAndPublicReflectsIt turns maintenance on; the flag file must not outlive this test.
        \App\Libraries\Maintenance::syncFlag(false);
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->tokenFor((new \App\Models\UserModel())->where('role', 'admin')->first());
        \Config\Database::connect()->table('settings')->whereIn('key', [
            'min_supported_version', 'latest_version', 'maintenance_enabled', 'maintenance_message_ar',
            'store_hours', 'feature_flags', 'policy_url_privacy', 'policy_url_terms', 'policy_url_returns',
            'policy_url_delivery', 'policy_url_delete_account', 'policy_url_contact', 'store_url', 'network_config',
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
        $this->assertSame(['privacy', 'terms', 'returns', 'delivery', 'delete_account', 'contact'], array_keys($d['policy_urls']));
        $this->assertIsInt($d['price_lock_hours']);
        $this->assertMatchesRegularExpression('/\A\d*\z/', $d['whatsapp_number']);
        $this->assertStringContainsString('public', $r->response()->getHeaderLine('Cache-Control'));
        $this->assertNotSame('', $r->response()->getHeaderLine('ETag'));
    }

    public function testStoreUrlDefaultsEmptyAndPolicyUrlsDeriveFromSite(): void
    {
        $d = $this->json($this->api('GET', '/api/v1/app-config'))['data'];
        $this->assertSame('', $d['store_url']);
        $this->assertSame(['privacy', 'terms', 'returns', 'delivery', 'delete_account', 'contact'], array_keys($d['policy_urls']));

        $svc = new \App\Services\AppConfigService(null, 'https://shop.example');
        $u = $svc->build()['policy_urls'];
        $this->assertSame('https://shop.example/privacy', $u['privacy']);
        $this->assertSame('https://shop.example/terms', $u['terms']);
        $this->assertSame('https://shop.example/returns', $u['returns']);
        $this->assertSame('https://shop.example/delivery', $u['delivery']);
        $this->assertSame('https://shop.example/delete-account', $u['delete_account']);
        $this->assertSame('https://shop.example/contact', $u['contact']);
    }

    public function testStoreUrlAndOverrides(): void
    {
        $this->api('PATCH', '/api/v1/admin/settings', $this->admin, [
            'store_url' => 'https://play.google.com/store/apps/details?id=sd.wex', 'policy_url_delivery' => 'https://x.example/d',
        ])->assertStatus(200);
        $d = $this->json($this->api('GET', '/api/v1/app-config'))['data'];
        $this->assertSame('https://play.google.com/store/apps/details?id=sd.wex', $d['store_url']);
        $this->assertSame('https://x.example/d', $d['policy_urls']['delivery']);
        $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['store_url' => ''])->assertStatus(200);
        $this->assertSame('', $this->json($this->api('GET', '/api/v1/app-config'))['data']['store_url']);
        foreach (['http://play.example/x', 'javascript:alert(1)', '/relative'] as $bad) {
            $r = $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['store_url' => $bad]);
            $r->assertStatus(422);
            $this->assertArrayHasKey('store_url', $this->json($r)['error']['fields'], $bad);
        }
    }

    public function testNetworkDefaults(): void
    {
        $n = $this->json($this->api('GET', '/api/v1/app-config'))['data']['network'];
        $this->assertSame([
            'slow_after_ms' => 12000, 'probe_slow_ms' => 2500, 'probe_fast_ms' => 1500, 'health_slow_ms' => 3000,
            'probe_timeout_ms' => 4000, 'health_timeout_ms' => 5000, 'grace_first_ms' => 3000, 'min_display_ms' => 4000,
            'back_online_min_visible_ms' => 10000, 'back_online_show_ms' => 2000, 'retry_interval_ms' => 30000,
            'fail_retry_gap_ms' => 4000, 'probe_retry_gap_ms' => 2000, 'device_offline_debounce_ms' => 2000,
            'probes' => ['https://connectivitycheck.gstatic.com/generate_204', 'https://www.cloudflare.com/cdn-cgi/trace'],
        ], $n);
    }

    public function testNetworkOverrideIsPartialAndFallsBackPerKey(): void
    {
        $this->api('PATCH', '/api/v1/admin/settings', $this->admin, [
            'network_config' => ['slow_after_ms' => 15000, 'probes' => ['https://example.com/ping']],
        ])->assertStatus(200);
        $n = $this->json($this->api('GET', '/api/v1/app-config'))['data']['network'];
        $this->assertSame(15000, $n['slow_after_ms']);
        $this->assertSame(['https://example.com/ping'], $n['probes']);
        $this->assertSame(2500, $n['probe_slow_ms']);
    }

    public function testNetworkValidation(): void
    {
        $bad = [
            ['slow_after_ms' => 10], ['slow_after_ms' => 'x'], ['slow_after_ms' => 999999], ['nope' => 1],
            ['probes' => ['http://insecure.example/x']], ['probes' => []],
            ['probes' => array_fill(0, 5, 'https://a.example/x')], ['probes' => ['javascript:alert(1)']], ['probes' => 'https://a.example'],
        ];
        foreach ($bad as $i => $v) {
            $r = $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['network_config' => $v]);
            $r->assertStatus(422);
            $this->assertArrayHasKey('network_config', $this->json($r)['error']['fields'], 'case ' . $i);
        }
        $this->assertSame(12000, $this->json($this->api('GET', '/api/v1/app-config'))['data']['network']['slow_after_ms']);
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
