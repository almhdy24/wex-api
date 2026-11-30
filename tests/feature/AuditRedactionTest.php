<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Libraries\AuditRedactor;
use App\Models\UserModel;
use App\Services\AuditLogService;
use App\Services\AuditRedactService;
use App\Services\TokenService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Wex;

/** @internal */
final class AuditRedactionTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $adminToken;
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $m = new UserModel();
        $u = $m->where('email', 'admin@wextechnology.com')->first();
        if (!$u) {
            $m->insert(['name' => 'Admin', 'email' => 'admin@wextechnology.com', 'role' => Wex::ROLE_ADMIN, 'is_active' => 1]);
            $u = $m->where('email', 'admin@wextechnology.com')->first();
        }
        $this->adminId    = (int) $u->id;
        $this->adminToken = (new TokenService())->generateAccessToken($u)['access_token'];
        $this->db->table('audit_logs')->where('id >', 0)->delete();
    }

    private function logs(string $qs = ''): array
    {
        $r = $this->withHeaders(['Authorization' => 'Bearer ' . $this->adminToken])->get('/api/v1/admin/audit-logs' . $qs);
        $r->assertStatus(200);

        return json_decode($r->getJSON(), true);
    }

    private function rawInsert(string $action, array $details, string $at = '2026-12-01 10:00:00'): int
    {
        $this->db->table('audit_logs')->insert(['user_id' => $this->adminId, 'action' => $action, 'entity' => 'settings', 'details' => json_encode($details), 'created_at' => $at]);

        return (int) $this->db->insertID();
    }

    public function testRedactorMasksSecretsAndBankNumbers(): void
    {
        $out = AuditRedactor::redact([
            'old' => ['bank_account_number' => '1234567890', 'otp_code' => '123456', 'api_key' => 'abc', 'bank_name' => 'بنك'],
            'new' => ['reviewer_account' => '{"enabled":true,"email":"r@x.sd","code":"999","code_hash":"h"}', 'password' => 'p'],
            'account_number' => '0011223344',
            'fields' => ['price', 'code'],
        ]);
        $this->assertSame('****7890', $out['old']['bank_account_number']);
        $this->assertSame(AuditRedactor::MASK, $out['old']['otp_code']);
        $this->assertSame(AuditRedactor::MASK, $out['old']['api_key']);
        $this->assertSame('بنك', $out['old']['bank_name']);
        $this->assertSame(['enabled' => true, 'email' => 'r@x.sd'], $out['new']['reviewer_account']);
        $this->assertSame(AuditRedactor::MASK, $out['new']['password']);
        $this->assertSame('****3344', $out['account_number']);
        $this->assertSame(['price', 'code'], $out['fields']);
        $this->assertSame($out, AuditRedactor::redact($out), 'idempotent');
    }

    public function testWriteTimeRedactionNeverStoresSecrets(): void
    {
        (new AuditLogService())->log($this->adminId, 'update_settings', 'settings', null, ['new' => ['bank_account_number' => '9876543210', 'reviewer_account' => ['enabled' => true, 'email' => 'a@b.sd', 'code_hash' => 'zzz']]]);
        $raw = (string) $this->db->table('audit_logs')->select('details')->get()->getRow()->details;
        $this->assertStringNotContainsString('9876543210', $raw);
        $this->assertStringNotContainsString('zzz', $raw);
        $this->assertStringContainsString('****3210', $raw);
    }

    public function testReadTimeRedactsLegacyRows(): void
    {
        $this->rawInsert('update_settings', ['new' => ['bank_account_number' => '5555666677', 'token' => 'tok']]);
        $json = json_encode($this->logs());
        $this->assertStringNotContainsString('5555666677', $json);
        $this->assertStringNotContainsString('tok"', $json);
        $this->assertStringContainsString('****6677', $json);
    }

    public function testScrubCommandServiceRewritesOldRowsInChunksAndIsIdempotent(): void
    {
        $a = $this->rawInsert('update_settings', ['new' => ['bank_account_number' => '5555666677']]);
        $this->rawInsert('x', ['ok' => 1]);
        $c = $this->rawInsert('update_settings', ['new' => ['secret' => 's3']]);
        $svc = new AuditRedactService();
        $r = $svc->run(0, 5.0, 1);
        $this->assertSame(3, $r['scanned']);
        $this->assertSame(2, $r['scrubbed']);
        $this->assertTrue($r['done']);
        $this->assertStringNotContainsString('5555666677', (string) $this->db->table('audit_logs')->where('id', $a)->get()->getRow()->details);
        $this->assertStringNotContainsString('s3"', (string) $this->db->table('audit_logs')->where('id', $c)->get()->getRow()->details);
        $this->assertSame(0, $svc->run(0, 5.0)['scrubbed']);
        $this->assertSame(0, $svc->run($c, 5.0)['scanned']);
    }

    public function testDateAndActionFiltersUseKhartoumDays(): void
    {
        // 2026-12-01 22:30 UTC is 2026-12-02 00:30 in Khartoum.
        $this->rawInsert('media_uploaded', [], '2026-12-01 22:30:00');
        $this->rawInsert('coupon_create', [], '2026-12-01 21:30:00');
        $this->rawInsert('email_test', [], '2026-12-03 09:00:00');

        $day2 = $this->logs('?date_from=2026-12-02&date_to=2026-12-02');
        $this->assertSame(['media_uploaded'], array_column($day2['data'], 'action'));
        $day1 = $this->logs('?date_from=2026-12-01&date_to=2026-12-01');
        $this->assertSame(['coupon_create'], array_column($day1['data'], 'action'));

        $this->assertCount(2, $this->logs('?action=media_*,coupon_create')['data']);
        $this->assertCount(1, $this->logs('?action=email_test&entity=settings')['data']);
        $this->assertCount(0, $this->logs('?entity=order')['data']);
    }

    public function testBadFiltersGiveContractError(): void
    {
        $r = $this->withHeaders(['Authorization' => 'Bearer ' . $this->adminToken])->get('/api/v1/admin/audit-logs?date_from=nope&action=Bad%20One');
        $r->assertStatus(422);
        $e = json_decode($r->getJSON(), true)['error'];
        $this->assertArrayHasKey('date_from', $e['fields']);
        $this->assertArrayHasKey('action', $e['fields']);
        $this->assertArrayHasKey('request_id', $e);
    }

    public function testCursorPagination(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->rawInsert('a' . $i, []);
        }
        $p1 = $this->logs('?limit=2');
        $this->assertCount(2, $p1['data']);
        $this->assertTrue($p1['meta']['has_more']);
        $p2 = $this->logs('?limit=2&cursor=' . urlencode($p1['meta']['next_cursor']));
        $this->assertSame(['a2', 'a1'], array_column($p2['data'], 'action'));
        $p3 = $this->logs('?limit=2&cursor=' . urlencode($p2['meta']['next_cursor']));
        $this->assertSame(['a0'], array_column($p3['data'], 'action'));
        $this->assertFalse($p3['meta']['has_more']);
        $this->assertNull($p3['meta']['next_cursor']);

        $bad = $this->withHeaders(['Authorization' => 'Bearer ' . $this->adminToken])->get('/api/v1/admin/audit-logs?limit=2&cursor=junk');
        $bad->assertStatus(422);
    }
}
