<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Models\UserModel;
use App\Services\IdempotencyService;
use App\Services\SettingService;
use App\Services\TokenService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Wex;

/** @internal */
final class PushBroadcastIdempotencyTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $adminToken;
    private string $staffToken;

    protected function setUp(): void
    {
        parent::setUp();
        $m = new UserModel();
        foreach ([Wex::ROLE_ADMIN => 'bc-admin@wex.sd', Wex::ROLE_STAFF => 'bc-staff@wex.sd', Wex::ROLE_CUSTOMER => 'bc-cust@wex.sd'] as $role => $email) {
            $u = $m->where('email', $email)->first();
            if (!$u) {
                $m->insert(['name' => 'U ' . $role, 'email' => $email, 'role' => $role, 'is_active' => 1]);
                $u = $m->where('email', $email)->first();
            }
            if ($role === Wex::ROLE_ADMIN) {
                $this->adminToken = (new TokenService())->generateAccessToken($u)['access_token'];
            }
            if ($role === Wex::ROLE_STAFF) {
                $this->staffToken = (new TokenService())->generateAccessToken($u)['access_token'];
            }
        }
        (new SettingService())->set('push_enabled', '1');
        $this->db->table('admin_idempotency_keys')->where('id >', 0)->delete();
    }

    private function send(array $body, array $headers = [], string $qs = '')
    {
        return $this->withHeaders($headers + ['Authorization' => 'Bearer ' . $this->adminToken])
            ->withBody(json_encode($body, JSON_UNESCAPED_UNICODE), 'application/json')
            ->post('/api/v1/admin/push/broadcast' . $qs);
    }

    private function sentCount(string $title): int
    {
        return $this->db->table('notifications')->where('title', $title)->countAllResults();
    }

    public function testDryRunReturnsRecipientCountAndSendsNothing(): void
    {
        $r = $this->send(['title' => 'dry-run-title', 'body' => 'نص', 'segment' => 'customers'], [], '?dry_run=1');
        $r->assertStatus(200);
        $d = json_decode($r->getJSON(), true)['data'];
        $expected = $this->db->table('users')->where('is_active', 1)->where('role', Wex::ROLE_CUSTOMER)->countAllResults();
        $this->assertTrue($d['dry_run']);
        $this->assertSame($expected, $d['targeted_users']);
        $this->assertArrayHasKey('push_reachable_users', $d);
        $this->assertSame(0, $this->sentCount('dry-run-title'));
        $this->assertSame(0, $this->db->table('admin_idempotency_keys')->countAllResults());
    }

    public function testDryRunStillValidates(): void
    {
        $this->send(['title' => '', 'body' => 'x', 'segment' => 'nobody'], [], '?dry_run=1')->assertStatus(422);
    }

    public function testSameKeySameBodyReplaysOnceSameKeyOtherBodyConflicts(): void
    {
        $body = ['title' => 'idem-title-1', 'body' => 'نص الإشعار', 'segment' => 'customers'];
        $first = $this->send($body, ['Idempotency-Key' => 'key-aaaaaaaa-1']);
        $first->assertStatus(200);
        $this->assertNull($first->response()->getHeaderLine('Idempotent-Replayed') ?: null);
        $count = $this->sentCount('idem-title-1');
        $this->assertGreaterThan(0, $count);

        $second = $this->send($body, ['Idempotency-Key' => 'key-aaaaaaaa-1']);
        $second->assertStatus(200);
        $this->assertSame('true', $second->response()->getHeaderLine('Idempotent-Replayed'));
        $this->assertSame(json_decode($first->getJSON(), true)['data'], json_decode($second->getJSON(), true)['data']);
        $this->assertSame($count, $this->sentCount('idem-title-1'), 'no second fan-out');

        $other = $this->send(['title' => 'idem-title-2'] + $body, ['Idempotency-Key' => 'key-aaaaaaaa-1']);
        $other->assertStatus(409);
        $this->assertSame('IDEMPOTENCY_KEY_REUSED', json_decode($other->getJSON(), true)['error']['code']);
    }

    public function testInvalidKeyIs422AndNoKeyStillSends(): void
    {
        $this->send(['title' => 't', 'body' => 'b'], ['Idempotency-Key' => 'short'])->assertStatus(422);
        $this->send(['title' => 'nokey-title', 'body' => 'b'])->assertStatus(200);
    }

    public function testKeysExpireAfter24Hours(): void
    {
        $svc = new IdempotencyService();
        $runs = 0;
        $act = function () use (&$runs): array { $runs++; return ['n' => $runs]; };
        $t0 = 1_800_000_000;
        $this->assertSame([['n' => 1], false], $svc->run(1, 'push_broadcast', 'expire-key-1', str_repeat('a', 64), $act, $t0));
        $this->assertSame([['n' => 1], true], $svc->run(1, 'push_broadcast', 'expire-key-1', str_repeat('a', 64), $act, $t0 + 86399));
        $this->assertSame([['n' => 2], false], $svc->run(1, 'push_broadcast', 'expire-key-1', str_repeat('b', 64), $act, $t0 + 86401));
    }

    public function testFailedActionFreesTheKey(): void
    {
        $svc = new IdempotencyService();
        try {
            $svc->run(1, 'push_broadcast', 'fail-key-001', str_repeat('c', 64), static function (): array { throw new \RuntimeException('boom'); });
            $this->fail('expected exception');
        } catch (\RuntimeException) {
        }
        $this->assertSame([['ok' => 1], false], $svc->run(1, 'push_broadcast', 'fail-key-001', str_repeat('c', 64), static fn (): array => ['ok' => 1]));
    }

    public function testStaffCannotBroadcast(): void
    {
        $this->send(['title' => 't', 'body' => 'b'], ['Authorization' => 'Bearer ' . $this->staffToken], '?dry_run=1')->assertStatus(403);
    }
}
