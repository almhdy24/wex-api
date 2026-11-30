<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\Mailer;
use CodeIgniter\Test\CIUnitTestCase;

/** Resend HTTP API transport: payload shape, failure handling, key hygiene, transport switch. */
final class MailerTest extends CIUnitTestCase
{
    private const KEY = 're_test_SECRETKEY_123456';

    protected function setUp(): void
    {
        parent::setUp();
        $this->env('MAIL_TRANSPORT', 'resend_api');
        $this->env('RESEND_API_KEY', self::KEY);
        $this->env('MAIL_FROM', 'noreply@mail.wex.test');
        $this->env('MAIL_FROM_NAME', 'Wex Technology');
    }

    protected function tearDown(): void
    {
        Mailer::useHttpOverride(null);
        foreach (['MAIL_TRANSPORT', 'RESEND_API_KEY', 'MAIL_FROM', 'MAIL_FROM_NAME', 'RESEND_API_URL'] as $k) {
            $this->env($k, null);
        }
        parent::tearDown();
    }

    private function env(string $k, ?string $v): void
    {
        if ($v === null) {
            putenv($k);
            unset($_ENV[$k], $_SERVER[$k]);

            return;
        }
        putenv("$k=$v");
        $_ENV[$k] = $_SERVER[$k] = $v;
    }

    public function testSuccessSendsExpectedPayloadAndBearerHeader(): void
    {
        $seen = [];
        Mailer::useHttpOverride(function (array $payload, array $headers) use (&$seen): array {
            $seen = [$payload, $headers];

            return ['status' => 200, 'body' => '{"id":"abc"}'];
        });

        $this->assertTrue(Mailer::send('buyer@example.test', 'Subject', '<p>Hi</p>', null, 'Hi'));
        [$payload, $headers] = $seen;
        $this->assertSame('Wex Technology <noreply@mail.wex.test>', $payload['from']);
        $this->assertSame(['buyer@example.test'], $payload['to']);
        $this->assertSame('Subject', $payload['subject']);
        $this->assertSame('<p>Hi</p>', $payload['html']);
        $this->assertSame('Bearer ' . self::KEY, $headers['Authorization']);
        $this->assertStringNotContainsString(self::KEY, json_encode($payload));
        $this->assertSame('', Mailer::lastError());
    }

    /** @dataProvider failureStatuses */
    public function testNon2xxIsFailureWithStatusAndNoKey(int $status): void
    {
        Mailer::useHttpOverride(fn (): array => ['status' => $status, 'body' => '{"name":"validation_error","message":"domain not verified"}']);

        $this->assertFalse(Mailer::send('buyer@example.test', 's', 'h'));
        $this->assertStringContainsString("resend http {$status}", Mailer::lastError());
        $this->assertStringContainsString('domain not verified', Mailer::lastError());
        $this->assertStringNotContainsString(self::KEY, Mailer::lastError());
    }

    public static function failureStatuses(): array
    {
        return [[401], [403], [422], [429], [500], [302], [0]];
    }

    public function testNetworkExceptionIsFailureWithoutDetails(): void
    {
        Mailer::useHttpOverride(function (): array {
            throw new \RuntimeException('cURL error 28 for https://api.resend.com/emails Bearer ' . self::KEY);
        });

        $this->assertFalse(Mailer::send('buyer@example.test', 's', 'h'));
        $this->assertStringContainsString('RuntimeException', Mailer::lastError());
        $this->assertStringNotContainsString(self::KEY, Mailer::lastError());
    }

    public function testMissingKeyOrFromFailsWithoutCallingHttp(): void
    {
        $calls = 0;
        Mailer::useHttpOverride(function () use (&$calls): array {
            $calls++;

            return ['status' => 200, 'body' => ''];
        });
        $this->env('RESEND_API_KEY', '');
        $this->assertFalse(Mailer::send('a@b.test', 's', 'h'));
        $this->assertSame('RESEND_API_KEY is not set', Mailer::lastError());

        $this->env('RESEND_API_KEY', self::KEY);
        $this->env('MAIL_FROM', '');
        $this->env('MAIL_FROM_EMAIL', '');
        // with no MAIL_FROM and no site host the sender is unknown
        if (Mailer::from() === '') {
            $this->assertFalse(Mailer::send('a@b.test', 's', 'h'));
        }
        $this->assertSame(0, $calls);
        $this->env('MAIL_FROM_EMAIL', null);
    }

    public function testTransportSelection(): void
    {
        $this->assertSame('resend_api', Mailer::transport());
        $this->env('MAIL_TRANSPORT', 'smtp');
        $this->assertSame('smtp', Mailer::transport());
        $this->env('MAIL_TRANSPORT', null);
        $this->assertSame('resend_api', Mailer::transport(), 'unset + key present => resend_api');
        $this->env('RESEND_API_KEY', null);
        $this->assertSame('smtp', Mailer::transport(), 'unset + no key => smtp');
        $this->env('MAIL_TRANSPORT', 'bogus');
        $this->assertSame('smtp', Mailer::transport());
    }

    public function testUnsubscribeAddressUsesFromDomain(): void
    {
        $this->assertSame('unsubscribe@mail.wex.test', Mailer::unsubscribeAddress());
    }

    public function testEndpointDefaultsToResendAndHonoursTheSandboxOverride(): void
    {
        $this->env('RESEND_API_URL', null);
        $this->assertSame('https://api.resend.com/emails', Mailer::endpoint());
        $this->env('RESEND_API_URL', 'http://127.0.0.1:8025/emails');
        $this->assertSame('http://127.0.0.1:8025/emails', Mailer::endpoint());
        $this->env('RESEND_API_URL', null);
    }
}
