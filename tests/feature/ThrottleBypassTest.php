<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Libraries\RuntimeEnv;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/**
 * SEC-01 / T-06: the throttle really returns 429 outside the testing environment, and rotating
 * junk Authorization headers does not mint fresh buckets.
 *
 * @internal
 */
final class ThrottleBypassTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $oldIp = '';

    protected function setUp(): void
    {
        parent::setUp();
        RuntimeEnv::override('staging');
        $this->oldIp = $_SERVER['REMOTE_ADDR'] ?? '';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.' . random_int(1, 250); // fresh bucket per test run
        \Config\Services::resetSingle('throttler');
    }

    protected function tearDown(): void
    {
        RuntimeEnv::override(null);
        $_SERVER['REMOTE_ADDR'] = $this->oldIp;
        parent::tearDown();
    }

    private function hit(string $auth)
    {
        return $this->withHeaders(['Authorization' => $auth, 'Content-Type' => 'application/json'])
            ->withBody(json_encode(['email' => 'nobody@example.com']))->post('api/v1/auth/email/request');
    }

    public function testRotatingJunkAuthorizationStillHitsTheIpBucket(): void
    {
        $limited = 0;
        for ($i = 0; $i < 14; $i++) { // limit is 10 per hour
            $r = $this->hit('Bearer junk-' . $i . '-' . bin2hex(random_bytes(4)));
            if ($r->response()->getStatusCode() === 429) {
                $limited++;
            }
        }
        $this->assertGreaterThanOrEqual(3, $limited, 'junk headers must not give fresh buckets');
    }

    public function testLimitedResponseUsesErrorContractAndRetryAfter(): void
    {
        for ($i = 0; $i < 11; $i++) {
            $r = $this->hit('Bearer x' . $i);
        }
        $r->assertStatus(429);
        $this->assertSame('RATE_LIMITED', json_decode($r->getJSON(), true)['error']['code']);
        $this->assertNotSame('', $r->response()->getHeaderLine('Retry-After'));
    }

    public function testVerifiedTokenGetsItsOwnBucketButIpBucketStillApplies(): void
    {
        $t = $this->tokenFor($this->makeUser('thr_user@example.com'));
        $codes = [];
        for ($i = 0; $i < 12; $i++) {
            $codes[] = $this->hit('Bearer ' . $t)->response()->getStatusCode();
        }
        $this->assertContains(429, $codes, 'a verified user is limited per user');
    }
}
