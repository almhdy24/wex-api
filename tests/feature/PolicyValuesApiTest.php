<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Libraries\BannedPhrases;
use App\Libraries\PolicyValues;
use App\Libraries\ReturnsPolicyGuard;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/** The 13 owner policy values: public read, admin save through PATCH /admin/settings, settings sync both ways. @internal */
final class PolicyValuesApiTest extends CIUnitTestCase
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
        \Config\Database::connect()->table('settings')->whereIn('key', ['policy_values', 'account_deletion_grace_days', 'order_retention_days'])->delete();
        $this->admin = $this->tokenFor((new \App\Models\UserModel())->where('role', 'admin')->first());
    }

    private function patch(array $body, ?string $token = null)
    {
        return $this->api('PATCH', '/api/v1/admin/settings', $token ?? $this->admin, $body);
    }

    private function values(): array
    {
        return $this->json($this->api('GET', '/api/v1/policies/values'))['data'];
    }

    private function setting(string $k): ?string
    {
        $r = \Config\Database::connect()->table('settings')->where('key', $k)->get()->getRowArray();

        return $r ? (string) $r['value'] : null;
    }

    public function testPublicValuesShapeAndOwnerDefaults(): void
    {
        $res = $this->api('GET', '/api/v1/policies/values');
        $res->assertStatus(200);
        $this->assertStringContainsString('max-age', $res->response()->getHeaderLine('Cache-Control'));
        $this->assertNotSame('', $res->response()->getHeaderLine('ETag'));
        $d = $this->json($res)['data'];
        $this->assertEqualsCanonicalizing(PolicyValues::KEYS, array_keys($d));
        $this->assertSame(['ar' => 'ويكس تكنولوجي', 'en' => 'Wex Technology'], $d['legal_entity']);
        $this->assertSame('support@wex-technology.com', $d['contact_email']);
        $this->assertSame('14', $d['grace_days']);
        $this->assertSame('1825', $d['retention_days']);
        foreach (['effective_date', 'hosting_country', 'delivery_time', 'failed_delivery'] as $k) {
            $this->assertSame('', $d[$k], $k);
        }
        $this->assertStringContainsString('لا يوجد إرجاع بعد الاستلام', $d['return_window']['ar']);
        $this->assertStringContainsString('قوانين جمهورية السودان', $d['governing_law']['ar']);
        $this->assertArrayHasKey('en', $d['liability']);
        $this->assertArrayHasKey('ar', $d['suspension_terms']);
        $this->assertArrayHasKey('ar', $d['refund_method']);
        // a revalidating client gets 304
        $etag = $res->response()->getHeaderLine('ETag');
        $this->api('GET', '/api/v1/policies/values', null, null, ['If-None-Match' => $etag])->assertStatus(304);
    }

    public function testDefaultsAreMatchedByTheWebValuesFileWhenPresent(): void
    {
        $f = dirname(ROOTPATH) . '/wex-web/src/content/policies/values.json';
        if (!is_file($f)) {
            $this->markTestSkipped('wex-web not next to wex-api');
        }
        $web = json_decode((string) file_get_contents($f), true);
        $def = PolicyValues::defaults();
        foreach (PolicyValues::KEYS as $k) {
            $w = $web[$k] ?? null;
            $this->assertEquals($w === null ? '' : $w, is_array($def[$k]) || $w === null ? $def[$k] : $def[$k], $k);
            if (is_array($w)) {
                $this->assertSame($w, $def[$k], $k);
            } elseif ($w !== null) {
                $this->assertSame((string) $w, $def[$k], $k);
            }
        }
    }

    public function testDefaultTextsPassTheScreeningTheyWouldMeetOnSave(): void
    {
        foreach (PolicyValues::defaults() as $k => $v) {
            foreach (is_array($v) ? $v : [$v] as $t) {
                $this->assertNull(BannedPhrases::check($t), $k);
                $this->assertSame([], ReturnsPolicyGuard::check($t), $k);
            }
        }
    }

    public function testAdminSavesAndMergesAndTheEndpointServesIt(): void
    {
        $this->patch(['policy_values' => ['hosting_country' => 'ألمانيا', 'delivery_time' => ['ar' => 'من يوم إلى ثلاثة أيام عمل', 'en' => 'one to three working days'], 'effective_date' => '2026-12-01']])->assertStatus(200);
        $this->patch(['policy_values' => ['failed_delivery' => 'نتواصل معك مرة أخرى']])->assertStatus(200);
        $d = $this->values();
        $this->assertSame('ألمانيا', $d['hosting_country']);
        $this->assertSame('2026-12-01', $d['effective_date']);
        $this->assertSame('one to three working days', $d['delivery_time']['en']);
        $this->assertSame('نتواصل معك مرة أخرى', $d['failed_delivery']);
        // the admin settings form reads the same effective object
        $all = $this->json($this->api('GET', '/api/v1/admin/settings', $this->admin))['data'];
        $this->assertSame('ألمانيا', $all['policy_values']['hosting_country']);
        // an empty value falls back to the built-in default
        $this->patch(['policy_values' => ['contact_email' => 'a@b.co']])->assertStatus(200);
        $this->assertSame('a@b.co', $this->values()['contact_email']);
        $this->patch(['policy_values' => ['contact_email' => '']])->assertStatus(200);
        $this->assertSame('support@wex-technology.com', $this->values()['contact_email']);
    }

    public function testValidation(): void
    {
        $bad = [
            'unknown key'       => [['nope' => 'x'], 'policy_values'],
            'not an object'     => [['a', 'b'], 'policy_values'],
            'too long'          => [['liability' => str_repeat('ا', 1001)], 'policy_values'],
            'bad date'          => [['effective_date' => '2026-13-40'], 'policy_values'],
            'date format'       => [['effective_date' => '01/12/2026'], 'policy_values'],
            'extra lang key'    => [['liability' => ['ar' => 'x', 'fr' => 'y']], 'policy_values'],
            'grace too big'     => [['grace_days' => 91], 'policy_values'],
            'grace zero'        => [['grace_days' => 0], 'policy_values'],
            'retention small'   => [['retention_days' => 29], 'policy_values'],
            'banned phrase'     => [['hosting_country' => 'جودة عالية'], 'policy_values'],
            'currency word'     => [['delivery_time' => 'السعر بالدولار'], 'policy_values'],
            'token inside'      => [['liability' => '{{brand}}'], 'policy_values'],
            'return promise'    => [['return_window' => 'الإرجاع خلال 7 أيام'], 'policy_values'],
        ];
        foreach ($bad as $label => [$pv, $field]) {
            $r = $this->patch(['policy_values' => $pv]);
            $r->assertStatus(422);
            $j = $this->json($r);
            $this->assertArrayHasKey($field, $j['error']['fields'], $label);
            $this->assertNotEmpty($j['error']['request_id'] ?? null, $label);
        }
        $this->assertNull($this->setting('policy_values'), 'nothing was stored by the rejected saves');
    }

    public function testSavingGraceAndRetentionSyncsTheSettings(): void
    {
        $this->patch(['policy_values' => ['grace_days' => 21, 'retention_days' => '2000']])->assertStatus(200);
        $this->assertSame('21', $this->setting('account_deletion_grace_days'));
        $this->assertSame('2000', $this->setting('order_retention_days'));
        $d = $this->values();
        $this->assertSame('21', $d['grace_days']);
        $this->assertSame('2000', $d['retention_days']);
    }

    public function testChangingTheSettingsUpdatesPolicyValues(): void
    {
        $this->patch(['account_deletion_grace_days' => 30, 'order_retention_days' => 400])->assertStatus(200);
        $this->assertSame('30', $this->values()['grace_days']);
        $this->assertSame('400', $this->values()['retention_days']);
        $stored = json_decode((string) $this->setting('policy_values'), true);
        $this->assertSame('30', $stored['grace_days']);
        $this->assertSame('400', $stored['retention_days']);
        // a conflicting pair in one request is refused
        $r = $this->patch(['account_deletion_grace_days' => 10, 'policy_values' => ['grace_days' => 11]]);
        $r->assertStatus(422);
        $this->assertSame('30', $this->setting('account_deletion_grace_days'));
    }

    public function testNonAdminCannotSaveAndStaffCannotEither(): void
    {
        $customer = $this->tokenFor($this->makeUser('pv-customer@example.test'));
        $this->patch(['policy_values' => ['hosting_country' => 'x']], $customer)->assertStatus(403);
        $this->api('PATCH', '/api/v1/admin/settings', null, ['policy_values' => ['hosting_country' => 'x']])->assertStatus(401);
        $this->assertSame('', $this->values()['hosting_country']);
    }

    public function testSaveWritesAnAuditEntry(): void
    {
        $this->patch(['policy_values' => ['hosting_country' => 'ألمانيا']])->assertStatus(200);
        $row = \Config\Database::connect()->table('audit_logs')->where('action', 'update_settings')->orderBy('id', 'DESC')->get()->getRowArray();
        $this->assertStringContainsString('policy_values', (string) $row['details']);
    }
}
