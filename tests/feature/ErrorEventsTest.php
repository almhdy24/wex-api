<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Libraries\ApiExceptionHandler;
use App\Libraries\RequestId;
use App\Models\ErrorEventModel;
use App\Services\CronRunner;
use App\Services\ErrorEventService;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/**
 * error_events: what is recorded (and what is not), duplicate refs, redaction of every column, prune, cron.
 *
 * @internal
 */
final class ErrorEventsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private const REF = 'a09bfd583c9c764b40736cfa157f2357';

    protected function setUp(): void
    {
        parent::setUp();
        \Config\Database::connect()->table('error_events')->truncate();
        ErrorEventService::resetRequest();
    }

    protected function tearDown(): void
    {
        \Config\Database::connect()->table('error_events')->truncate();
        unset($_SERVER['REMOTE_ADDR']);
        parent::tearDown();
    }

    /** @return list<array<string,mixed>> */
    private function rows(): array
    {
        return \Config\Database::connect()->table('error_events')->orderBy('id')->get()->getResultArray();
    }

    /** A request object for driving the exception handler directly (no HTTP stack). */
    private function fakeRequest(string $method, string $url, array $headers = []): IncomingRequest
    {
        $req = new IncomingRequest(config('App'), new URI($url), null, new UserAgent());
        $req->setMethod($method);
        foreach ($headers as $k => $v) {
            $req->setHeader($k, $v);
        }

        return $req;
    }

    private function fail500(IncomingRequest $req, string $ref = self::REF, string $msg = 'boom'): void
    {
        RequestId::set($ref);
        ErrorEventService::resetRequest();
        (new ApiExceptionHandler())->render(new \RuntimeException($msg), $req, service('response'), 500);
    }

    // ---- which statuses/paths are written -------------------------------------------------------------

    public function testExpiredAccessTokenReturnsNormal401DirectlyFromFilter(): void
    {
        $token = \Firebase\JWT\JWT::encode(['sub' => 1, 'exp' => time() - 3600], (string) env('JWT_SECRET'), 'HS256');
        $request = $this->fakeRequest('GET', 'http://localhost/api/v1/alerts', ['Authorization' => 'Bearer ' . $token]);
        $response = (new \App\Filters\AuthFilter())->before($request);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('UNAUTHORIZED', json_decode($response->getJSON(), true)['error']['code']);
        $this->assertSame([], $this->rows());
    }

    public function testConnectionLimitReturns503WithoutAnotherDatabaseWrite(): void
    {
        $req = $this->fakeRequest('GET', 'http://localhost/api/v1/products');
        $failure = new \CodeIgniter\Database\Exceptions\DatabaseException(
            "Unable to connect to the database. User demo already has more than 'max_user_connections' active connections"
        );
        $response = (new ApiExceptionHandler())->render($failure, $req, service('response'), 500);
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('2', $response->getHeaderLine('Retry-After'));
        $this->assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
        $this->assertStringNotContainsString('demo', $response->getJSON());
        $this->assertSame('SERVICE_UNAVAILABLE', json_decode($response->getJSON(), true)['error']['code']);
        $this->assertSame([], $this->rows());
        $this->assertFalse(\App\Libraries\DatabaseCapacity::exhausted(new \RuntimeException('Too many connections')));
    }

    public function testServerErrorIsRecordedOnAnyPath(): void
    {
        $this->fail500($this->fakeRequest('GET', 'http://localhost/api/v1/products/samsung-s23?q=secretquery'));
        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame(self::REF, $rows[0]['ref']);
        $this->assertSame('GET', $rows[0]['method']);
        $this->assertSame('products/samsung-s23', $rows[0]['path']);
        $this->assertSame(500, (int) $rows[0]['status']);
        $this->assertSame('RuntimeException', $rows[0]['exception_class']);
        $this->assertSame('boom', $rows[0]['safe_message']);
        $this->assertSame(0, (int) $rows[0]['repeat_count']);
    }

    public function testHealthPingAndSnapshotsAreNeverRecorded(): void
    {
        foreach (['health', 'health/live', 'ping', 'snapshots/home'] as $i => $p) {
            $this->fail500($this->fakeRequest('GET', 'http://localhost/api/v1/' . $p), str_repeat((string) $i, 32));
        }
        $this->assertCount(0, $this->rows());
    }

    public function testRecordingRulesByStatusAndPath(): void
    {
        $yes = [[500, 'x'], [503, 'products'], [599, 'me'], [401, 'auth/email/verify'], [403, 'orders'], [422, 'orders/5/payment-proof'],
            [422, 'payment-proof/1'], [403, 'admin/orders/5'], [401, 'admin/payments'], [422, 'auth/email/request']];
        $no  = [[404, 'orders/5'], [429, 'orders'], [409, 'orders'], [400, 'auth/x'], [401, 'me'], [422, 'products'], [403, 'admin/users'],
            [500, 'health'], [200, 'orders'], [302, 'orders'], [401, 'ordersx'], [401, 'authx/y']];
        foreach ($yes as [$st, $p]) {
            $this->assertTrue(ErrorEventService::shouldRecord($st, $p), "$st $p");
        }
        foreach ($no as [$st, $p]) {
            $this->assertFalse(ErrorEventService::shouldRecord($st, $p), "$st $p");
        }
    }

    public function testHttpLevelRecordingOfWatchedAndUnwatchedFailures(): void
    {
        $ref = 'b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1';
        // 422 on auth: recorded, with the client headers
        $r = $this->withHeaders(['X-Request-Id' => $ref, 'X-App-Version' => '2.3.1+45', 'X-Platform' => 'Android', 'Content-Type' => 'application/json'])
            ->withBody('{}')->call('post', 'api/v1/auth/email/request');
        $this->assertSame(422, $r->response()->getStatusCode());
        // 401 on /me: not a watched path
        $this->withHeaders(['X-Request-Id' => 'c2c2c2c2c2c2c2c2c2c2c2c2c2c2c2c2'])->get('api/v1/me');
        // 404: never
        $this->withHeaders(['X-Request-Id' => 'd3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3'])->get('api/v1/nonexistent-xyz');
        // 401 on orders: recorded (filter-built error path)
        $this->withHeaders(['X-Request-Id' => 'e4e4e4e4e4e4e4e4e4e4e4e4e4e4e4e4', 'X-Client' => 'native'])->get('api/v1/orders');
        // 403 customer on admin/orders: recorded with user id
        $u = $this->makeUser('err_events_cust@example.com');
        $this->withHeaders(['X-Request-Id' => 'f5f5f5f5f5f5f5f5f5f5f5f5f5f5f5f5', 'Authorization' => 'Bearer ' . $this->tokenFor($u)])->get('api/v1/admin/orders');

        $by = array_column($this->rows(), null, 'ref');
        $this->assertSame([$ref, 'e4e4e4e4e4e4e4e4e4e4e4e4e4e4e4e4', 'f5f5f5f5f5f5f5f5f5f5f5f5f5f5f5f5'], array_keys($by));
        $this->assertSame('auth/email/request', $by[$ref]['path']);
        $this->assertSame('POST', $by[$ref]['method']);
        $this->assertSame('2.3.1+45', $by[$ref]['app_version']);
        $this->assertSame('android', $by[$ref]['platform']);
        $this->assertSame('unknown', $by['e4e4e4e4e4e4e4e4e4e4e4e4e4e4e4e4']['platform']);
        $this->assertNull($by['e4e4e4e4e4e4e4e4e4e4e4e4e4e4e4e4']['user_id']);
        $this->assertSame(403, (int) $by['f5f5f5f5f5f5f5f5f5f5f5f5f5f5f5f5']['status']);
        $this->assertSame((int) $u->id, (int) $by['f5f5f5f5f5f5f5f5f5f5f5f5f5f5f5f5']['user_id']);
    }

    public function testLoggingFailureNeverBreaksTheRequest(): void
    {
        $db = \Config\Database::connect();
        $db->query('ALTER TABLE error_events RENAME TO error_events_gone');
        try {
            $res = $this->withHeaders(['Content-Type' => 'application/json'])->withBody('{}')->call('post', 'api/v1/auth/email/request');
            $this->assertSame(422, $res->response()->getStatusCode());
            $this->assertNotSame('', json_decode($res->getJSON(), true)['error']['request_id']);
            $this->fail500($this->fakeRequest('GET', 'http://localhost/api/v1/x')); // must not throw
        } finally {
            $db->query('ALTER TABLE error_events_gone RENAME TO error_events');
        }
        $this->assertTrue(true);
    }

    // ---- duplicates ----------------------------------------------------------------------------------

    public function testSameRefTwiceKeepsFirstRowAndBumpsRepeatCount(): void
    {
        $this->fail500($this->fakeRequest('GET', 'http://localhost/api/v1/first'), self::REF, 'first message');
        $this->fail500($this->fakeRequest('POST', 'http://localhost/api/v1/second'), self::REF, 'second message');
        $this->fail500($this->fakeRequest('POST', 'http://localhost/api/v1/third'), self::REF, 'third message');
        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame('first', $rows[0]['path']);
        $this->assertSame('first message', $rows[0]['safe_message']);
        $this->assertSame(2, (int) $rows[0]['repeat_count']);
    }

    public function testOneRequestWritesOneRowEvenWhenTwoLayersReport(): void
    {
        $req = $this->fakeRequest('GET', 'http://localhost/api/v1/x');
        RequestId::set(self::REF);
        ErrorEventService::resetRequest();
        $svc = new ErrorEventService();
        $svc->record($req, 500, new \RuntimeException('a'));
        $svc->record($req, 500, new \RuntimeException('a'));
        $this->assertSame(0, (int) $this->rows()[0]['repeat_count']);
    }

    // ---- redaction: scan every column -----------------------------------------------------------------

    public function testNoSecretEverLandsInAnyColumn(): void
    {
        $jwt   = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dBjftJeZ4CVPmB92K27uhbUJU1p1r';
        $email = 'victim.person@example.com';
        $phone = '+249912345678';
        $ip    = '203.0.113.77';
        $iban  = 'SD2144600000123456789012';
        $hex   = 'deadbeefcafebabe0123456789abcdef0123456789';
        $secrets = [$jwt, $email, $phone, $ip, $iban, $hex, 'hunter2-PASSWORD', 'queryvalue-SECRET', 'refresh_tok_ABC', 'victim.person', '912345678', 'secretqueryval'];
        $_SERVER['REMOTE_ADDR'] = $ip;

        $url = 'http://localhost/api/v1/orders/' . $jwt . '/' . $email . '/' . ltrim($phone, '+') . '/' . $hex
            . '?token=queryvalue-SECRET&email=' . $email . '&secret=secretqueryval';
        $req = $this->fakeRequest('POST', $url, [
            'Authorization' => 'Bearer ' . $jwt, 'Cookie' => 'refresh=refresh_tok_ABC', 'X-App-Version' => '1.0.0', 'X-Platform' => 'web',
        ]);
        $this->fail500($req, self::REF, "Exception for $email phone $phone ip $ip Bearer $jwt iban $iban hex $hex password=hunter2-PASSWORD "
            . "token: refresh_tok_ABC https://x.test/p?code=1&secret=secretqueryval INSERT INTO users VALUES ('victim.person', '0912345678')");

        // and through the real HTTP stack: body + query + headers of a failing watched request
        $this->withHeaders(['Authorization' => 'Bearer ' . $jwt, 'Content-Type' => 'application/json', 'X-Request-Id' => 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1'])
            ->withBody(json_encode(['email' => $email, 'password' => 'hunter2-PASSWORD', 'phone' => $phone]))
            ->call('post', 'api/v1/auth/email/verify?token=queryvalue-SECRET&email=' . $email);

        $rows = $this->rows();
        $this->assertGreaterThanOrEqual(2, count($rows));
        foreach ($rows as $row) {
            foreach ($row as $col => $val) {
                foreach ($secrets as $secret) {
                    $this->assertStringNotContainsString($secret, (string) $val, "column $col leaked $secret");
                }
                $this->assertStringNotContainsString('?', $col === 'safe_message' ? '' : (string) $val, "column $col holds a query string");
            }
        }
        $this->assertSame('[x]', explode('/', $rows[0]['path'])[1]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) $rows[0]['ip_hash']);
        $this->assertLessThanOrEqual(200, mb_strlen((string) $rows[0]['safe_message']));
    }

    public function testTableHasExactlyTheDocumentedColumnsAndNoSecretColumn(): void
    {
        $cols = \Config\Database::connect()->getFieldNames('error_events');
        $this->assertSame(ErrorEventModel::COLUMNS, $cols);
        $this->assertSame([
            'id', 'ref', 'created_at', 'method', 'path', 'status', 'exception_class', 'safe_message', 'user_id',
            'app_version', 'platform', 'duration_ms', 'ip_hash', 'repeat_count',
        ], $cols);
        foreach ($cols as $c) {
            $this->assertDoesNotMatchRegularExpression('/token|password|email|phone|body|header|cookie|query|receipt|image|secret|^ip$|authorization/i', $c);
        }
    }

    public function testRefIsUnique(): void
    {
        $db  = \Config\Database::connect();
        $row = ['ref' => self::REF, 'created_at' => gmdate('Y-m-d H:i:s'), 'method' => 'GET', 'path' => 'x', 'status' => 500, 'platform' => 'web'];
        $db->table('error_events')->insert($row);
        $this->expectException(\Throwable::class);
        $db->table('error_events')->insert($row);
    }

    // ---- retention ------------------------------------------------------------------------------------

    private function seedAges(array $daysAgo): void
    {
        $db = \Config\Database::connect();
        foreach ($daysAgo as $i => $d) {
            $db->table('error_events')->insert([
                'ref' => str_pad(dechex($i + 1), 32, '0', STR_PAD_LEFT), 'created_at' => gmdate('Y-m-d H:i:s', time() - (int) ($d * 86400)),
                'method' => 'GET', 'path' => 'x', 'status' => 500, 'platform' => 'web',
            ]);
        }
    }

    public function testPruneDeletesOlderThanThirtyDaysAndKeepsNewer(): void
    {
        $this->seedAges([31, 45, 100, 29, 1, 0]);
        $this->assertSame(3, (new ErrorEventService())->prune());
        $left = array_map(static fn ($r) => (int) hexdec($r['ref']), $this->rows());
        $this->assertSame([4, 5, 6], $left);
    }

    public function testPruneWorksInChunksAndStopsAtTheBudget(): void
    {
        $this->seedAges(array_fill(0, 5, 40));
        $svc = new ErrorEventService();
        // a deadline already in the past still does exactly one chunk
        $this->assertSame(2, $svc->prune(2, microtime(true) - 1));
        $this->assertCount(3, $this->rows());
        // no deadline: loops until nothing is left
        $this->assertSame(3, $svc->prune(2));
        $this->assertCount(0, $this->rows());
    }

    public function testPruneSparkCommandIsRegisteredAndRuns(): void
    {
        $this->seedAges([40, 1]);
        ob_start();
        command('errors:prune');
        ob_end_clean();
        $this->assertCount(1, $this->rows());
    }

    public function testCronRunsPruneAtMostOncePerDay(): void
    {
        $stateFile = WRITEPATH . 'cron_state.json';
        $backup    = is_file($stateFile) ? file_get_contents($stateFile) : null;
        try {
            $st = $backup ? json_decode($backup, true) : [];
            unset($st['errors_prune_day']);
            file_put_contents($stateFile, json_encode($st));

            $n = 0;
            $task = ['errors:prune' => static function () use (&$n): int { $n++; return 0; }];
            (new CronRunner($task))->run(5.0);
            (new CronRunner($task))->run(5.0);
            $this->assertSame(1, $n);

            // the default task list really contains it
            $prop = new \ReflectionProperty(CronRunner::class, 'tasks');
            $this->assertArrayHasKey('errors:prune', $prop->getValue(new CronRunner()));
        } finally {
            $backup === null ? @unlink($stateFile) : file_put_contents($stateFile, $backup);
        }
    }
}
