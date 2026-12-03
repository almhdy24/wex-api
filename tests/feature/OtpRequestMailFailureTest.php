<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Libraries\Mailer;
use App\Models\OtpCodeModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/** Sign-in is email-OTP only: a failed send must be loud, retryable at once, and reveal nothing about the email. */
final class OtpRequestMailFailureTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    /** @var array<string,string|false> */
    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['MAIL_DRIVER' => 'send', 'MAIL_TRANSPORT' => 'resend_api', 'RESEND_API_KEY' => 're_test_key_123456', 'MAIL_FROM' => 'noreply@mail.wex.test'] as $k => $v) {
            $this->saved[$k] = getenv($k);
            putenv("$k=$v");
            $_ENV[$k] = $_SERVER[$k] = $v;
        }
    }

    protected function tearDown(): void
    {
        Mailer::useHttpOverride(null);
        foreach ($this->saved as $k => $v) {
            $v === false ? putenv($k) : putenv("$k=$v");
            if ($v === false) {
                unset($_ENV[$k], $_SERVER[$k]);
            } else {
                $_ENV[$k] = $_SERVER[$k] = $v;
            }
        }
        parent::tearDown();
    }

    private function request(string $email): \CodeIgniter\Test\TestResponse
    {
        return $this->withBody(json_encode(['email' => $email]))->post('api/v1/auth/email/request');
    }

    private function codes(string $email): int
    {
        return (new OtpCodeModel())->where('email', $email)->countAllResults();
    }

    public function testFailedSendIsAFriendly503AndTheCodeIsDiscarded(): void
    {
        Mailer::useHttpOverride(fn (): array => ['status' => 403, 'body' => '{"message":"domain not verified"}']);
        $email = 'fail_' . uniqid() . '@wex.sd';

        $res = $this->request($email);

        $res->assertStatus(503);
        $body = json_decode($res->getJSON(), true);
        $this->assertSame('MAIL_UNAVAILABLE', $body['error']['code']);
        $this->assertSame('تعذّر إرسال رمز التحقق الآن. حاول مرة أخرى بعد قليل.', $body['error']['message']);
        $this->assertNotEmpty($body['error']['request_id']);
        $this->assertStringNotContainsString('domain not verified', $res->getJSON(), 'provider details never reach the client');
        $this->assertStringNotContainsString('re_test_key', $res->getJSON());
        $this->assertSame(0, $this->codes($email), 'the undelivered code must not stay valid or burn the allowance');
    }

    public function testRetryAfterFailureSucceedsImmediately(): void
    {
        $email = 'retry_' . uniqid() . '@wex.sd';
        Mailer::useHttpOverride(fn (): array => ['status' => 500, 'body' => 'oops']);
        $this->request($email)->assertStatus(503);

        Mailer::useHttpOverride(fn (): array => ['status' => 200, 'body' => '{"id":"x"}']);
        $this->request($email)->assertStatus(200);
        $this->assertSame(1, $this->codes($email));
    }

    public function testNoDifferenceBetweenKnownAndUnknownEmails(): void
    {
        $known   = 'admin@wex.sd'; // seeded account in the test DB; any address behaves the same
        $unknown = 'nobody_' . uniqid() . '@wex.sd';

        Mailer::useHttpOverride(fn (): array => ['status' => 500, 'body' => '']);
        $a = json_decode($this->request($known)->getJSON(), true);
        $b = json_decode($this->request($unknown)->getJSON(), true);
        unset($a['error']['request_id'], $b['error']['request_id'], $a['meta'], $b['meta']);
        $this->assertSame($a, $b);

        Mailer::useHttpOverride(fn (): array => ['status' => 200, 'body' => '{}']);
        $a = json_decode($this->request($known)->getJSON(), true);
        $b = json_decode($this->request('nobody2_' . uniqid() . '@wex.sd')->getJSON(), true);
        unset($a['meta'], $b['meta']);
        $this->assertSame($a, $b);
    }
}
