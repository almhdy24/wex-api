<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Phase 1.6: strict CORS, cookie-CSRF guard, rate limits registered on abuse-prone routes.
 *
 * @internal
 */
final class SecurityHardeningTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    protected function tearDown(): void
    {
        putenv('CORS_ALLOWED_ORIGINS');
        unset($_ENV['CORS_ALLOWED_ORIGINS'], $_SERVER['CORS_ALLOWED_ORIGINS']);
        parent::tearDown();
    }

    private function fresh(): self
    {
        // FeatureTestTrait reuses the shared response service; headers from a previous call would leak.
        \Config\Services::resetSingle('response');

        return $this;
    }

    private function setCors(string $v): void
    {
        putenv('CORS_ALLOWED_ORIGINS=' . $v);
        $_ENV['CORS_ALLOWED_ORIGINS'] = $_SERVER['CORS_ALLOWED_ORIGINS'] = $v;
    }

    public function testAllowedOriginIsEchoedNotWildcard(): void
    {
        $this->setCors('https://shop.example');
        $r = $this->fresh()->withHeaders(['Origin' => 'https://shop.example'])->get('api/v1/ping');
        $this->assertSame('https://shop.example', $r->response()->getHeaderLine('Access-Control-Allow-Origin'));
    }

    public function testUnknownOriginGetsNoCorsHeaders(): void
    {
        $this->setCors('https://shop.example');
        $r = $this->fresh()->withHeaders(['Origin' => 'https://evil.example'])->get('api/v1/ping');
        $this->assertSame('', $r->response()->getHeaderLine('Access-Control-Allow-Origin'));
        $this->assertSame('', $r->response()->getHeaderLine('Access-Control-Allow-Credentials'));
    }

    public function testWildcardInEnvNeverMatchesCredentialedRequests(): void
    {
        $this->setCors('*');
        $r = $this->fresh()->withHeaders(['Origin' => 'https://evil.example'])->get('api/v1/ping');
        $this->assertSame('', $r->response()->getHeaderLine('Access-Control-Allow-Origin'));
        $this->assertNotSame('*', $r->response()->getHeaderLine('Access-Control-Allow-Origin'));
    }

    public function testRefreshFromForeignOriginWithCookieIsRefused(): void
    {
        $this->setCors('https://shop.example');
        $r = $this->withHeaders(['Origin' => 'https://evil.example', 'Cookie' => 'wex_refresh_token=abc'])
            ->post('api/v1/auth/refresh');
        $r->assertStatus(403);
        $this->assertSame('FORBIDDEN', json_decode($r->getJSON(), true)['error']['code'] ?? null);
    }

    /** A browser on the site's own address is same-site: the guard must not refuse it (found by the package smoke test). */
    public function testRefreshFromTheSitesOwnOriginIsNotRefusedByTheCsrfGuard(): void
    {
        $this->setCors('');
        $host = (string) parse_url((string) config('App')->baseURL, PHP_URL_HOST);
        $r = $this->withHeaders(['Origin' => 'https://' . $host, 'Cookie' => 'wex_refresh_token=not-a-real-token'])
            ->post('api/v1/auth/refresh');
        $this->assertNotSame(403, $r->response()->getStatusCode(), 'same-site origin must reach the token check');
        $this->assertSame(401, $r->response()->getStatusCode(), 'an invalid cookie is a plain 401');
    }

    public function testLogoutFromForeignOriginWithCookieIsRefused(): void
    {
        $this->setCors('https://shop.example');
        $this->withHeaders(['Origin' => 'https://evil.example', 'Cookie' => 'wex_refresh_token=abc'])
            ->post('api/v1/auth/logout')->assertStatus(403);
    }

    public function testSecurityHeadersPresent(): void
    {
        $h = $this->get('api/v1/ping')->response();
        $this->assertSame('nosniff', $h->getHeaderLine('X-Content-Type-Options'));
        $this->assertSame('DENY', $h->getHeaderLine('X-Frame-Options'));
        $this->assertSame('no-referrer', $h->getHeaderLine('Referrer-Policy'));
        $this->assertStringContainsString("default-src 'none'", $h->getHeaderLine('Content-Security-Policy'));
    }

    /** @return array<string, array{string,string}> */
    public static function throttledRoutes(): array
    {
        return [
            'google auth'       => ['post', 'api/v1/auth/google'],
            'otp request'       => ['post', 'api/v1/auth/email/request'],
            'otp verify'        => ['post', 'api/v1/auth/email/verify'],
            'token refresh'     => ['post', 'api/v1/auth/refresh'],
            'order create'      => ['post', 'api/v1/orders'],
            'order cancel'      => ['post', 'api/v1/orders/([^/]+)/cancel'],
            'proof upload'      => ['post', 'api/v1/orders/([^/]+)/payment-proof'],
            'promo events'      => ['post', 'api/v1/promotions/([0-9]+)/events'],
            'search suggest'    => ['get', 'api/v1/search/suggestions'],
            'deletion request'  => ['post', 'api/v1/account/deletion-request'],
            'deletion confirm'  => ['post', 'api/v1/account/deletion-request/confirm'],
            'deletion code'     => ['post', 'api/v1/account/deletion-code'],
            'deletion authed'   => ['delete', 'api/v1/account/request-deletion'],
            'wishlist add'      => ['post', 'api/v1/wishlist'],
            'coupon validate'   => ['post', 'api/v1/coupons/validate'],
            'cart quote'        => ['post', 'api/v1/cart/quote'],
        ];
    }

    /**
     * @dataProvider throttledRoutes
     */
    public function testRouteHasThrottleFilter(string $method, string $uri): void
    {
        $this->get('api/v1/ping'); // boots the route collection
        $filters = service('routes')->getFiltersForRoute($uri, strtoupper($method));
        $names   = array_map(static fn ($f) => explode(':', (string) $f)[0], $filters);
        $this->assertContains('throttle', $names, "$method $uri has no throttle filter");
    }
}
