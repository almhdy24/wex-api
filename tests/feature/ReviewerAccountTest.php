<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/** Reviewer account: off by default, exact email+code only, customer role only, rate limited, audited, masked. @internal */
final class ReviewerAccountTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private const EMAIL = 'store.reviewer@example.com';
    private const CODE  = 'Review-Code-2026';
    private string $admin = '';

    protected function setUp(): void
    {
        parent::setUp();
        $db = \Config\Database::connect();
        $adm = (new \App\Models\UserModel())->where('role', 'admin')->first();
        $this->admin = $this->tokenFor($adm);
        $db->table('settings')->where('key', 'reviewer_account')->delete();
        $db->table('users')->where('email', self::EMAIL)->delete();
        $db->table('otp_codes')->where('email', self::EMAIL)->delete();
        cache()->delete('reviewer_fail_' . sha1(self::EMAIL));
    }

    private function enable(array $over = []): void
    {
        $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['reviewer_account' => $over + ['enabled' => true, 'email' => self::EMAIL, 'code' => self::CODE]])->assertStatus(200);
    }

    private function login(string $email, string $code)
    {
        return $this->api('POST', '/api/v1/auth/email/verify', null, ['email' => $email, 'code' => $code, 'name' => 'مراجع']);
    }

    public function testDisabledByDefault(): void
    {
        $this->login(self::EMAIL, self::CODE)->assertStatus(422);
        $this->login(self::EMAIL, '123456')->assertStatus(422);
    }

    public function testEnabledLoginWorksAndIsACustomerAndAudited(): void
    {
        $this->enable();
        $r = $this->login(self::EMAIL, self::CODE);
        $r->assertStatus(200);
        $d = $this->json($r)['data'];
        $this->assertSame('customer', $d['user']['role']);
        $db = \Config\Database::connect();
        $this->assertSame(1, $db->table('audit_logs')->where('action', 'reviewer_login')->like('details', self::EMAIL)->countAllResults() > 0 ? 1 : 0);
        // The same code never opens another email, and an unrelated user is unaffected.
        $this->login('someone.else@example.com', self::CODE)->assertStatus(422);
        // Reviewer cannot reach admin routes.
        $this->api('GET', '/api/v1/admin/settings', $d['access_token'])->assertStatus(403);
    }

    public function testWrongCodeIsRejectedAndRateLimited(): void
    {
        $this->enable();
        for ($i = 0; $i < 5; $i++) {
            $this->login(self::EMAIL, 'wrong-code-' . $i)->assertStatus(422);
        }
        $this->login(self::EMAIL, self::CODE)->assertStatus(429); // locked even with the right code
    }

    public function testNoOtpMailIsSentForReviewerEmail(): void
    {
        $this->enable();
        $this->api('POST', '/api/v1/auth/email/request', null, ['email' => self::EMAIL])->assertStatus(200);
        $this->assertSame(0, \Config\Database::connect()->table('otp_codes')->where('email', self::EMAIL)->countAllResults());
    }

    public function testStaffEmailCannotBeConfiguredNorBypassed(): void
    {
        $adm = (new \App\Models\UserModel())->where('role', 'admin')->first();
        $r = $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['reviewer_account' => ['enabled' => true, 'email' => $adm->email, 'code' => self::CODE]]);
        $r->assertStatus(422);
        $this->assertArrayHasKey('reviewer_account', $this->json($r)['error']['fields']);
        // Even a hand-edited row cannot log a staff account in.
        \Config\Database::connect()->table('settings')->insert(['key' => 'reviewer_account', 'value' => json_encode([
            'enabled' => true, 'email' => $adm->email, 'code_hash' => password_hash(self::CODE, PASSWORD_DEFAULT)]), 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $this->login($adm->email, self::CODE)->assertStatus(422);
    }

    public function testValidationAndMasking(): void
    {
        $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['reviewer_account' => ['enabled' => true, 'email' => 'bad', 'code' => self::CODE]])->assertStatus(422);
        $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['reviewer_account' => ['enabled' => true, 'email' => self::EMAIL, 'code' => 'short']])->assertStatus(422);
        $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['reviewer_account' => ['enabled' => true, 'email' => self::EMAIL]])->assertStatus(422); // no code yet
        $this->enable();
        $all = $this->api('GET', '/api/v1/admin/settings', $this->admin)->getJSON();
        $this->assertStringNotContainsString(self::CODE, $all);
        $this->assertStringNotContainsString('code_hash', $all);
        $this->assertTrue(json_decode($all, true)['data']['reviewer_account']['code_set']);
        $audit = json_encode(\Config\Database::connect()->table('audit_logs')->where('action', 'update_settings')->orderBy('id', 'DESC')->get(3)->getResultArray());
        $this->assertStringNotContainsString('$2y$', $audit);
        // never exposed publicly
        foreach (['/api/v1/app-config', '/api/v1/shop'] as $u) {
            $this->assertStringNotContainsString(self::EMAIL, (string) $this->api('GET', $u)->getJSON());
        }
        // updating without code keeps the old one; turning off blocks login
        $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['reviewer_account' => ['enabled' => false]])->assertStatus(200);
        $this->login(self::EMAIL, self::CODE)->assertStatus(422);
        $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['reviewer_account' => ['enabled' => true]])->assertStatus(200);
        $this->login(self::EMAIL, self::CODE)->assertStatus(200);
    }
}
