<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\ClientPlatform;
use App\Libraries\ErrorEventSanitizer;
use CodeIgniter\Test\CIUnitTestCase;

/** @internal */
final class ErrorEventSanitizerTest extends CIUnitTestCase
{
    public function testPathKeepsIdsSlugsOrderNumbersAndDropsQuery(): void
    {
        $this->assertSame('orders/15/payment-proof', ErrorEventSanitizer::path('/api/v1/orders/15/payment-proof?token=abc&email=a@b.co'));
        $this->assertSame('orders/WX-20261202-0042', ErrorEventSanitizer::path('api/v1/orders/WX-20261202-0042'));
        $this->assertSame('products/samsung-galaxy-s23-ultra', ErrorEventSanitizer::path('/api/v1/products/samsung-galaxy-s23-ultra'));
        $this->assertSame('x/123e4567-e89b-12d3-a456-426614174000', ErrorEventSanitizer::path('/api/v1/x/123e4567-e89b-12d3-a456-426614174000'));
        $this->assertSame('admin/orders', ErrorEventSanitizer::path('/index.php/api/v1/admin/orders/'));
    }

    public function testPathMasksSecretLookingSegments(): void
    {
        $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.abcdefghijk';
        foreach ([$jwt, 'a09bfd583c9c764b40736cfa157f2357', 'user@example.com', 'user%40example.com', '0912345678', 'AbCdEf0123456789xyzQWE'] as $seg) {
            $out = ErrorEventSanitizer::path('/api/v1/auth/' . $seg . '/verify');
            $this->assertSame('auth/[x]/verify', $out, $seg);
        }
        $this->assertLessThanOrEqual(255, strlen(ErrorEventSanitizer::path('/' . str_repeat('a/', 400))));
    }

    public function testMessageScrubsEverySensitiveShape(): void
    {
        $dirty = 'fail for amina@example.com phone +249912345678 call 0912345678 ip 41.78.9.10 and 2001:db8::ff00:42:8329 '
            . 'Bearer abc.def.ghi jwt eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.sigpart iban SD2144600000123456789012 '
            . 'hex 0123456789abcdef0123 password=hunter2 token: s3cr3tvalue url https://x.test/a?code=123456&x=y '
            . "SQL VALUES ('private-value')";
        $out = ErrorEventSanitizer::message($dirty);
        foreach (['amina', 'example.com', '249912345678', '0912345678', '41.78.9.10', '2001:db8', 'abc.def.ghi', 'eyJhbGci', 'SD2144600000123456789012',
            '0123456789abcdef0123', 'hunter2', 's3cr3tvalue', 'code=123456', 'private-value'] as $secret) {
            $this->assertStringNotContainsString($secret, $out, $secret);
        }
        $this->assertLessThanOrEqual(200, mb_strlen(ErrorEventSanitizer::message(str_repeat('كلمة ', 200))));
    }

    public function testMessageKeepsHarmlessArabicText(): void
    {
        $this->assertSame('الطلب غير موجود', ErrorEventSanitizer::message('الطلب غير موجود'));
    }

    public function testAppVersionAndPlatform(): void
    {
        $this->assertSame('1.4.2+37', ErrorEventSanitizer::appVersion('1.4.2+37'));
        $this->assertNull(ErrorEventSanitizer::appVersion(''));
        $this->assertNull(ErrorEventSanitizer::appVersion('1.0 <script>'));
        $this->assertSame(20, strlen((string) ErrorEventSanitizer::appVersion(str_repeat('1', 40))));
        $this->assertSame(ClientPlatform::Android, ClientPlatform::fromHeader(' Android '));
        $this->assertSame(ClientPlatform::Unknown, ClientPlatform::fromHeader('native'));
        $this->assertSame(ClientPlatform::Unknown, ClientPlatform::fromHeader(''));
        $this->assertSame(['android', 'ios', 'web', 'admin', 'unknown'], array_map(static fn ($c) => $c->value, ClientPlatform::cases()));
    }

    public function testIpHashIsKeyedSixteenHexAndNeverTheIp(): void
    {
        $h = ErrorEventSanitizer::ipHash('203.0.113.7');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $h);
        $this->assertSame($h, ErrorEventSanitizer::ipHash('203.0.113.7'));
        $this->assertNotSame($h, ErrorEventSanitizer::ipHash('203.0.113.8'));
        $this->assertNotSame(substr(hash('sha256', '203.0.113.7'), 0, 16), $h, 'must be keyed (HMAC), not a bare hash');
    }
}
