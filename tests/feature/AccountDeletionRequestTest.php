<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Models\UserModel;
use App\Services\AccountDeletionService;
use App\Services\AuthService;
use App\Services\GoogleAuthService;
use App\Services\OtpService;
use App\Services\SettingService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Firebase\JWT\JWT;
use Tests\Support\Concerns\SeedsAccountFootprint;
use Tests\Support\Concerns\StoreFixtures;

/** Phase 1.5: request flow with re-auth, grace period, cancel, public flow, legacy DELETE /me. @internal */
final class AccountDeletionRequestTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;
    use SeedsAccountFootprint;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    protected function setUp(): void
    {
        parent::setUp();
        (new SettingService())->set('account_deletion_grace_days', '14');
    }

    private function fresh(string $tag): array
    {
        $email = "del_{$tag}@example.com";
        $this->wipeFootprint($email, $tag);
        $u = $this->makeUser($email);

        return [$u, $this->tokenFor($u), $email];
    }

    private function row(int $id): array
    {
        return \Config\Database::connect()->table('users')->where('id', $id)->get()->getRowArray();
    }

    private function deletionCode(string $email): string
    {
        return (new OtpService())->generate('delete:' . $email);
    }

    public function testRequiresAuthentication(): void
    {
        $this->api('DELETE', 'api/v1/account/request-deletion', null, ['code' => '123456'])->assertStatus(401);
        $this->api('GET', 'api/v1/account/export')->assertStatus(401);
    }

    public function testRequestWithoutProofIsRejectedWithFields(): void
    {
        [$u, $t] = $this->fresh('np');
        $res = $this->api('DELETE', 'api/v1/account/request-deletion', $t, []);
        $res->assertStatus(422);
        $err = $this->json($res)['error'];
        $this->assertSame('VALIDATION_FAILED', $err['code']);
        $this->assertArrayHasKey('code', $err['fields']);
        $this->assertNull($this->row((int) $u->id)['deletion_requested_at']);
    }

    public function testWrongOrLoginPurposeCodeIsRejected(): void
    {
        [$u, $t, $email] = $this->fresh('wc');
        $this->deletionCode($email);
        $this->api('DELETE', 'api/v1/account/request-deletion', $t, ['code' => '000000'])->assertStatus(422);

        // a sign-in code is not a deletion confirmation
        $login = (new OtpService())->generate($email);
        $this->api('DELETE', 'api/v1/account/request-deletion', $t, ['code' => $login])->assertStatus(422);
        $this->assertNull($this->row((int) $u->id)['deletion_requested_at']);
    }

    public function testFreshOtpSchedulesDeletionAfterGraceDays(): void
    {
        (new SettingService())->set('account_deletion_grace_days', '5');
        [$u, $t, $email] = $this->fresh('ok');
        $this->seedFootprint($u, 'ok');
        $code = $this->deletionCode($email);
        $res  = $this->api('DELETE', 'api/v1/account/request-deletion', $t, ['code' => $code]);
        $res->assertStatus(200);

        $row = $this->row((int) $u->id);
        $this->assertNotNull($row['deletion_requested_at']);
        $delta = strtotime($row['deletion_scheduled_at']) - strtotime($row['deletion_requested_at']);
        $this->assertSame(5 * 86400, $delta);
        $this->assertSame('pending_deletion', $this->json($res)['data']['status']);
        $this->assertNotEmpty($this->json($res)['data']['scheduled_at']);
        // nothing is purged during the grace period, but every session is closed
        $db = \Config\Database::connect();
        $this->assertSame(0, $db->table('refresh_tokens')->where('user_id', $u->id)->where('revoked_at IS NULL')->countAllResults());
        $this->assertSame(1, $db->table('orders')->where('user_id', $u->id)->where('anonymized_at IS NULL')->countAllResults());

        // the code is single use
        $this->api('DELETE', 'api/v1/account/request-deletion', $t, ['code' => $code])->assertStatus(422);
        @unlink(WRITEPATH . 'uploads/proofs/test_ok.jpg');
    }

    public function testRepeatedRequestKeepsTheOriginalDate(): void
    {
        [$u, $t, $email] = $this->fresh('rep');
        $this->api('DELETE', 'api/v1/account/request-deletion', $t, ['code' => $this->deletionCode($email)])->assertStatus(200);
        $first = $this->row((int) $u->id)['deletion_scheduled_at'];
        $this->api('DELETE', 'api/v1/account/request-deletion', $t, ['code' => $this->deletionCode($email)])->assertStatus(200);
        $this->assertSame($first, $this->row((int) $u->id)['deletion_scheduled_at']);
    }

    public function testDeletionCodeEndpointMailsCodeWithoutLeakingItInResponse(): void
    {
        [, $t, $email] = $this->fresh('dc');
        $res = $this->api('POST', 'api/v1/account/deletion-code', $t);
        $res->assertStatus(200);
        $this->assertStringNotContainsString('"code"', $res->getJSON());
        $this->assertSame(1, \Config\Database::connect()->table('otp_codes')->where('email', 'delete:' . $email)->where('consumed_at IS NULL')->countAllResults());
    }

    public function testStaffAccountsCannotUseTheCustomerFlow(): void
    {
        $u = $this->makeUser('del_staff@example.com', 'staff');
        $t = $this->tokenFor($u);
        $code = $this->deletionCode('del_staff@example.com');
        $this->api('DELETE', 'api/v1/account/request-deletion', $t, ['code' => $code])->assertStatus(403);
    }

    public function testCancelEndpointClearsRequest(): void
    {
        [$u, $t, $email] = $this->fresh('can');
        $this->api('DELETE', 'api/v1/account/request-deletion', $t, ['code' => $this->deletionCode($email)])->assertStatus(200);
        $this->api('POST', 'api/v1/account/cancel-deletion', $t)->assertStatus(200);
        $row = $this->row((int) $u->id);
        $this->assertNull($row['deletion_requested_at']);
        $this->assertNull($row['deletion_scheduled_at']);
        $this->api('POST', 'api/v1/account/cancel-deletion', $t)->assertStatus(409);
    }

    public function testLoginCancelsPendingDeletionAndNotifiesOwner(): void
    {
        [$u, , $email] = $this->fresh('login');
        $t = $this->tokenFor($u);
        $this->api('DELETE', 'api/v1/account/request-deletion', $t, ['code' => $this->deletionCode($email)])->assertStatus(200);

        $code = (new OtpService())->generate($email);
        $auth = (new AuthService())->verifyEmailOtp($email, $code);
        $this->assertNotEmpty($auth['access_token']);

        $row = $this->row((int) $u->id);
        $this->assertNull($row['deletion_requested_at']);
        $this->assertNull($row['deletion_scheduled_at']);
        $db = \Config\Database::connect();
        $this->assertGreaterThan(0, $db->table('notifications')->where('user_id', $u->id)->where('type', 'account_deletion_cancelled')->countAllResults());
        $this->assertGreaterThan(0, $db->table('email_outbox')->where('user_id', $u->id)->where('template', 'account_deletion_cancelled')->countAllResults());
    }

    public function testGoogleTokenIsAValidFreshReauth(): void
    {
        [$u, , $email] = $this->fresh('goo');
        \Config\Database::connect()->table('users')->where('id', $u->id)->update(['google_id' => 'g-uid-1']);
        [$jwks, $key] = $this->mockKeys();
        $svc = new AccountDeletionService(null, null, new GoogleAuthService($jwks));
        $user = (new UserModel())->find($u->id);

        // token of another Google account is refused
        try {
            $svc->requestWithGoogle($user, $this->idToken($key, 'someone-else', 'other@example.com'));
            $this->fail('mismatch must be refused');
        } catch (\App\Exceptions\ValidationFailedException $e) {
            $this->assertArrayHasKey('id_token', $e->getErrors());
        }
        $this->assertNull($this->row((int) $u->id)['deletion_requested_at']);

        $r = $svc->requestWithGoogle($user, $this->idToken($key, 'g-uid-1', $email));
        $this->assertNotNull($r['scheduled_at']);
        $this->assertNotNull($this->row((int) $u->id)['deletion_scheduled_at']);
    }

    public function testPublicFlowDoesNotRevealWhetherTheEmailExists(): void
    {
        [$u, , $email] = $this->fresh('pub');
        $db = \Config\Database::connect();
        $db->table('otp_codes')->where('email', 'delete:' . $email)->delete();

        $known   = $this->api('POST', 'api/v1/account/deletion-request', null, ['email' => $email]);
        $unknown = $this->api('POST', 'api/v1/account/deletion-request', null, ['email' => 'nobody_' . bin2hex(random_bytes(3)) . '@example.com']);
        $known->assertStatus(200);
        $unknown->assertStatus(200);
        $this->assertSame($this->json($known), $this->json($unknown));
        $this->assertSame(1, $db->table('otp_codes')->where('email', 'delete:' . $email)->countAllResults());

        // cooldown must not become an oracle either
        $again = $this->api('POST', 'api/v1/account/deletion-request', null, ['email' => $email]);
        $again->assertStatus(200);
        $this->assertSame($this->json($known), $this->json($again));

        // confirm: unknown email and wrong code look identical
        $w1 = $this->api('POST', 'api/v1/account/deletion-request/confirm', null, ['email' => $email, 'code' => '000000']);
        $w2 = $this->api('POST', 'api/v1/account/deletion-request/confirm', null, ['email' => 'nobody@example.com', 'code' => '000000']);
        $w1->assertStatus(422);
        $w2->assertStatus(422);
        $e1 = $this->json($w1)['error'];
        $e2 = $this->json($w2)['error'];
        unset($e1['request_id'], $e2['request_id']);
        $this->assertSame($e1, $e2);

        $code = $this->deletionCode($email);
        $ok = $this->api('POST', 'api/v1/account/deletion-request/confirm', null, ['email' => $email, 'code' => $code]);
        $ok->assertStatus(200);
        $this->assertNotNull($this->row((int) $u->id)['deletion_scheduled_at']);
    }

    public function testPublicRequestValidatesEmailShape(): void
    {
        $this->api('POST', 'api/v1/account/deletion-request', null, ['email' => 'not-an-email'])->assertStatus(422);
        $this->api('POST', 'api/v1/account/deletion-request/confirm', null, ['email' => 'a@b.co'])->assertStatus(422);
    }

    public function testPublicFlowIgnoresStaffSilently(): void
    {
        $this->makeUser('del_staff2@example.com', 'admin');
        $res = $this->api('POST', 'api/v1/account/deletion-request', null, ['email' => 'del_staff2@example.com']);
        $res->assertStatus(200);
        $this->assertSame(0, \Config\Database::connect()->table('otp_codes')->where('email', 'delete:del_staff2@example.com')->countAllResults());
    }

    /** SEC-02: DELETE /me no longer purges on an access token alone. */
    public function testLegacyDeleteMeRequiresReauthAndOnlySchedules(): void
    {
        [$u, $t] = $this->fresh('leg');
        $f = $this->seedFootprint($u, 'leg');
        $this->api('DELETE', 'api/v1/me', $t)->assertStatus(422);
        foreach ($this->footprintCounts($f) as $table => $n) {
            $this->assertGreaterThan(0, $n, "$table must survive an un-reauthenticated DELETE /me");
        }
        $row = $this->row((int) $u->id);
        $this->assertNull($row['purged_at']);
        $this->assertSame(1, (int) $row['is_active']);
    }

    public function testStaffCannotUseLegacyDeleteMe(): void
    {
        $admin = $this->makeUser('del_admin_legacy@example.com', 'admin');
        $this->api('DELETE', 'api/v1/me', $this->tokenFor($admin), ['code' => '123456'])->assertStatus(403);
    }

    /** @return array{0:array,1:string} */
    private function mockKeys(): array
    {
        $res = openssl_pkey_new(['digest_alg' => 'sha256', 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($res, $private);
        $d = openssl_pkey_get_details($res);
        $b = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');

        return [['keys' => [['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'k1', 'n' => $b($d['rsa']['n']), 'e' => $b($d['rsa']['e'])]]], $private];
    }

    private function idToken(string $key, string $sub, string $email): string
    {
        $now = time();

        return JWT::encode([
            'iss' => 'https://accounts.google.com', 'aud' => 'sample-web-client-id.apps.googleusercontent.com', 'sub' => $sub,
            'email' => $email, 'email_verified' => true, 'name' => 'x', 'iat' => $now, 'exp' => $now + 3600,
        ], $key, 'RS256', 'k1');
    }
}
