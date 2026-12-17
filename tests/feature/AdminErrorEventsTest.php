<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;
use Tests\Support\Libraries\JsonSchemaLite;

/**
 * Admin error reference lookup: GET /admin/error-events/{ref} and the filtered, cursor-paged list.
 *
 * @internal
 */
final class AdminErrorEventsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private const REF       = 'a09bfd583c9c764b40736cfa157f2357';
    private const NOT_FOUND = 'لا يوجد سجل لهذا الرقم. غالبًا لم يصل الطلب إلى الخادم بسبب ضعف اتصال العميل أو أنه مرّ عليه أكثر من 30 يومًا.';

    private string $admin = '';
    private int $custId   = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $db = \Config\Database::connect();
        $db->table('error_events')->truncate();
        $db->table('audit_logs')->where('action', 'error_lookup')->delete();
        $this->admin  = $this->tokenFor($this->makeUser('err_lookup_admin@example.com', 'admin'));
        $this->custId = (int) $this->makeUser('err_lookup_cust@example.com')->id;
    }

    protected function tearDown(): void
    {
        $db = \Config\Database::connect();
        $db->table('error_events')->truncate();
        $db->table('audit_logs')->where('action', 'error_lookup')->delete();
        parent::tearDown();
    }

    /** @param array<string,mixed> $o */
    private function seedErrorEvent(string $ref, array $o = []): void
    {
        \Config\Database::connect()->table('error_events')->insert($o + [
            'ref' => $ref, 'created_at' => gmdate('Y-m-d H:i:s'), 'method' => 'POST', 'path' => 'orders/15/payment-proof', 'status' => 403,
            'exception_class' => 'ForbiddenException', 'safe_message' => 'ليس لديك صلاحية', 'user_id' => $this->custId, 'app_version' => '1.4.2',
            'platform' => 'android', 'duration_ms' => 42, 'ip_hash' => '0123456789abcdef', 'repeat_count' => 1,
        ]);
    }

    private function get(string $path, ?string $token = null): array
    {
        $res = $this->api('GET', $path, $token ?? $this->admin);

        return [$res->response()->getStatusCode(), $this->json($res), $res];
    }

    public function testLookupReturnsTheDocumentedShape(): void
    {
        $this->seedErrorEvent(self::REF);
        [$st, $b] = $this->get('/api/v1/admin/error-events/' . self::REF);
        $this->assertSame(200, $st);
        $d = $b['data'];
        $this->assertSame(self::REF, $d['ref']);
        $this->assertSame(403, $d['status']);
        $this->assertSame('POST', $d['method']);
        $this->assertSame('orders/15/payment-proof', $d['path']);
        $this->assertSame(['id' => $this->custId, 'name' => 'مستخدم اختبار'], $d['user']);
        $this->assertSame('العميل ليس صاحب هذا الطلب أو لا يملك الصلاحية.', $d['hint_ar']);
        $this->assertSame('android', $d['platform']);
        $this->assertSame(1, $d['repeat_count']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $d['created_at']);
        $this->assertArrayNotHasKey('ip_hash', $d);
        $this->assertArrayNotHasKey('user_id', $d);
        $this->assertSame([], (new JsonSchemaLite(json_decode((string) file_get_contents(ROOTPATH . 'docs/contracts/error-event.json'), true)))->validate($d));
    }

    public function testRefIsTrimmedAndLowercased(): void
    {
        $this->seedErrorEvent(self::REF);
        [$st, $b] = $this->get('/api/v1/admin/error-events/' . rawurlencode('  ' . strtoupper(self::REF) . ' '));
        $this->assertSame(200, $st);
        $this->assertSame(self::REF, $b['data']['ref']);
    }

    public function testMissingRowIs404WithTheOwnerMessage(): void
    {
        [$st, $b] = $this->get('/api/v1/admin/error-events/' . str_repeat('0', 32));
        $this->assertSame(404, $st);
        $this->assertSame('NOT_FOUND', $b['error']['code']);
        $this->assertSame(self::NOT_FOUND, $b['error']['message']);
        $this->assertSame(self::NOT_FOUND, $b['message']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $b['error']['request_id']);
    }

    /** @return array<string,array{0:string}> */
    public static function badRefs(): array
    {
        return ['short' => ['abc123'], 'long' => [str_repeat('a', 33)], 'non hex' => [str_repeat('g', 32)], 'dash' => ['a09bfd58-3c9c-764b-4073-6cfa157f2357']];
    }

    /** @dataProvider badRefs */
    public function testMalformedRefIs422WithArabicMessage(string $ref): void
    {
        [$st, $b] = $this->get('/api/v1/admin/error-events/' . $ref);
        $this->assertSame(422, $st);
        $this->assertSame('VALIDATION_FAILED', $b['error']['code']);
        $this->assertSame(['رقم المرجع يتكون من 32 حرفًا وأرقامًا لاتينية (0-9 وa-f). انسخه كما ظهر للعميل.'], $b['error']['fields']['ref']);
        $this->assertSame(0, (int) \Config\Database::connect()->table('audit_logs')->where('action', 'error_lookup')->countAllResults());
    }

    public function testOnlyAdminMayLookUp(): void
    {
        $this->seedErrorEvent(self::REF);
        $staff = $this->tokenFor($this->makeUser('err_lookup_staff@example.com', 'staff'));
        $cust  = $this->tokenFor($this->makeUser('err_lookup_cust@example.com'));
        foreach (['/api/v1/admin/error-events/' . self::REF, '/api/v1/admin/error-events'] as $url) {
            $this->assertSame(403, $this->get($url, $staff)[0], "staff $url");
            $this->assertSame(403, $this->get($url, $cust)[0], "customer $url");
            $this->assertSame(401, $this->api('GET', $url)->response()->getStatusCode(), "anonymous $url");
        }
        $this->assertSame(0, (int) \Config\Database::connect()->table('audit_logs')->where('action', 'error_lookup')->countAllResults());
    }

    public function testEveryLookupIsAuditedWithTheRefOnly(): void
    {
        $this->seedErrorEvent(self::REF);
        $this->get('/api/v1/admin/error-events/' . self::REF);
        $this->get('/api/v1/admin/error-events/' . str_repeat('1', 32));
        $rows = \Config\Database::connect()->table('audit_logs')->where('action', 'error_lookup')->orderBy('id')->get()->getResultArray();
        $this->assertCount(2, $rows);
        $this->assertSame('error_event', $rows[0]['entity']);
        $d0 = json_decode($rows[0]['details'], true);
        $this->assertSame(['ref' => self::REF, 'found' => true], $d0);
        $this->assertSame(['ref' => str_repeat('1', 32), 'found' => false], json_decode($rows[1]['details'], true));
        $this->assertNotNull($rows[0]['user_id']);
    }

    // ---- list -----------------------------------------------------------------------------------------

    private function seedList(): void
    {
        $now = time();
        $mk  = static fn (int $i): string => str_pad((string) $i, 32, '0', STR_PAD_LEFT);
        $this->seedErrorEvent($mk(1), ['status' => 500, 'path' => 'products/x', 'platform' => 'web', 'app_version' => '1.0.0', 'user_id' => null, 'created_at' => gmdate('Y-m-d H:i:s', $now - 5 * 86400)]);
        $this->seedErrorEvent($mk(2), ['status' => 422, 'path' => 'auth/email/verify', 'platform' => 'ios', 'app_version' => '1.4.2', 'created_at' => gmdate('Y-m-d H:i:s', $now - 3 * 86400)]);
        $this->seedErrorEvent($mk(3), ['status' => 403, 'path' => 'orders/9', 'platform' => 'android', 'app_version' => '1.4.2', 'created_at' => gmdate('Y-m-d H:i:s', $now - 86400)]);
        $this->seedErrorEvent($mk(4), ['status' => 403, 'path' => 'admin/orders/9', 'platform' => 'admin', 'app_version' => '2.0.0', 'created_at' => gmdate('Y-m-d H:i:s', $now)]);
    }

    /** @return list<string> refs ending digit */
    private function listRefs(string $qs): array
    {
        [$st, $b] = $this->get('/api/v1/admin/error-events' . $qs);
        $this->assertSame(200, $st, $qs . ' ' . json_encode($b));

        return array_map(static fn (array $i): string => ltrim($i['ref'], '0'), $b['data']);
    }

    public function testListNewestFirstAndFilters(): void
    {
        $this->seedList();
        $this->assertSame(['4', '3', '2', '1'], $this->listRefs(''));
        $this->assertSame(['4', '3'], $this->listRefs('?status=403'));
        $this->assertSame(['3'], $this->listRefs('?endpoint=orders'));
        $this->assertSame(['4'], $this->listRefs('?endpoint=admin/orders'));
        $this->assertSame(['3', '2'], $this->listRefs('?app_version=1.4.2'));
        $this->assertSame(['2'], $this->listRefs('?platform=ios'));
        $from = gmdate('Y-m-d', time() - 3 * 86400);
        $this->assertSame(['4', '3', '2'], $this->listRefs('?date_from=' . $from));
        $this->assertSame(['1'], $this->listRefs('?date_to=' . gmdate('Y-m-d', time() - 4 * 86400)));
        $this->assertSame(['3'], $this->listRefs('?status=403&platform=android&endpoint=orders'));
    }

    public function testListCursorPagination(): void
    {
        $this->seedList();
        [, $p1] = $this->get('/api/v1/admin/error-events?limit=3');
        $this->assertCount(3, $p1['data']);
        $this->assertTrue($p1['meta']['has_more']);
        $this->assertSame(3, $p1['meta']['limit']);
        $this->assertNotEmpty($p1['meta']['next_cursor']);
        [, $p2] = $this->get('/api/v1/admin/error-events?limit=3&cursor=' . urlencode($p1['meta']['next_cursor']));
        $this->assertCount(1, $p2['data']);
        $this->assertFalse($p2['meta']['has_more']);
        $this->assertNull($p2['meta']['next_cursor']);
        // a cursor from other filters is refused
        [$st] = $this->get('/api/v1/admin/error-events?limit=3&status=403&cursor=' . urlencode($p1['meta']['next_cursor']));
        $this->assertSame(422, $st);
        // list items match the contract
        $v = JsonSchemaLite::forDefinition(json_decode((string) file_get_contents(ROOTPATH . 'docs/contracts/error-event.json'), true), 'errorEvent');
        foreach ($p1['data'] as $item) {
            $this->assertSame([], $v->validate($item));
        }
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function badQueries(): array
    {
        return [
            'limit 51' => ['?limit=51', 'limit'], 'limit 0' => ['?limit=0', 'limit'], 'status text' => ['?status=abc', 'status'],
            'status 99' => ['?status=99', 'status'], 'platform' => ['?platform=symbian', 'platform'], 'endpoint' => ['?endpoint=' . rawurlencode('a b;drop'), 'endpoint'],
            'date' => ['?date_from=yesterday', 'date_from'], 'version' => ['?app_version=' . rawurlencode('<b>'), 'app_version'],
        ];
    }

    /** @dataProvider badQueries */
    public function testListRejectsBadFilters(string $qs, string $field): void
    {
        [$st, $b] = $this->get('/api/v1/admin/error-events' . $qs);
        $this->assertSame(422, $st);
        $this->assertArrayHasKey($field, $b['error']['fields']);
    }

    public function testListIsNotAudited(): void
    {
        $this->seedList();
        $this->get('/api/v1/admin/error-events');
        $this->assertSame(0, (int) \Config\Database::connect()->table('audit_logs')->where('action', 'error_lookup')->countAllResults());
    }

    public function testContractIsStrictAndTheEnumsMatchTheCode(): void
    {
        $file = json_decode((string) file_get_contents(ROOTPATH . 'docs/contracts/error-event.json'), true);
        $this->seedErrorEvent(self::REF);
        $d = $this->get('/api/v1/admin/error-events/' . self::REF)[1]['data'];
        $v = JsonSchemaLite::forDefinition($file, 'errorEvent');
        $this->assertSame([], $v->validate($d));
        $this->assertNotSame([], $v->validate($d + ['ip' => '1.2.3.4']), 'an extra field (e.g. an IP) must fail the contract');
        $this->assertSame(array_map(static fn ($c) => $c->value, \App\Enums\ClientPlatform::cases()), $file['definitions']['errorEvent']['properties']['platform']['enum']);
        $this->assertSame(array_keys($file['definitions']['errorEvent']['properties']), array_keys($d));
    }
}
