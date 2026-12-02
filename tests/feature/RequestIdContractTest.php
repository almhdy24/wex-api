<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\RequestId;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Client-generated reference contract: a valid X-Request-Id (32 hex, any case) is used and lowercased, anything
 * else is replaced by a server id, and the one id is echoed in the header and in error.request_id on every error type.
 *
 * @internal
 */
final class RequestIdContractTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private const REF = 'a09bfd583c9c764b40736cfa157f2357';

    public function testSanitizeAcceptsOnlyThirtyTwoHex(): void
    {
        $this->assertSame(self::REF, RequestId::sanitize(self::REF));
        $this->assertSame(self::REF, RequestId::sanitize(strtoupper(self::REF)));
        foreach ([
            '', 'abc', str_repeat('a', 31), str_repeat('a', 33), str_repeat('a', 64),
            str_repeat('g', 32), 'a09bfd583c9c764b40736cfa157f235-', 'client-req-0001',
            self::REF . "\n", " " . self::REF, "a09bfd583c9c764b\r\nX-A: b0736cfa157f2357",
            '<script>alert(1)</script>aaaaaaa',
        ] as $bad) {
            $this->assertNull(RequestId::sanitize($bad), 'should reject: ' . json_encode($bad));
        }
    }

    public function testGeneratedIdIsThirtyTwoLowerHex(): void
    {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', RequestId::generate());
    }

    public function testValidIdIsUsedOnSuccessAndUppercaseIsLowercased(): void
    {
        $ok = $this->withHeaders(['X-Request-Id' => self::REF])->get('api/v1/ping');
        $this->assertSame(self::REF, $ok->response()->getHeaderLine('X-Request-Id'));

        $up = $this->withHeaders(['X-Request-Id' => strtoupper(self::REF)])->get('api/v1/ping');
        $this->assertSame(self::REF, $up->response()->getHeaderLine('X-Request-Id'));
    }

    /** @return array<string,array{0:string}> */
    public static function malformed(): array
    {
        return [
            'too short' => ['abc123'],
            'too long'  => [self::REF . 'ab'],
            'non hex'   => ['zzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzz'],
            'old shape' => ['client-req-0001'],
            'html'      => ['<b>' . str_repeat('a', 29)],
        ];
    }

    /** @dataProvider malformed */
    public function testMalformedIdIsReplacedNeverEchoed(string $bad): void
    {
        $res  = $this->withHeaders(['X-Request-Id' => $bad])->get('api/v1/me');
        $body = json_decode($res->getJSON(), true);
        $hdr  = $res->response()->getHeaderLine('X-Request-Id');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $hdr);
        $this->assertNotSame($bad, $hdr);
        $this->assertSame($hdr, $body['error']['request_id']);
    }

    /** @return array<string,array{0:string,1:string,2:int}> */
    public static function errorPaths(): array
    {
        return [
            'auth 401'            => ['get', 'api/v1/me', 401],
            'not found 404'       => ['get', 'api/v1/nonexistent-route-xyz', 404],
            'validation 422'      => ['post', 'api/v1/auth/email/request', 422],
            'wrong method'        => ['get', 'api/v1/auth/email/request', 404],
        ];
    }

    /** @dataProvider errorPaths */
    public function testEveryErrorTypeEchoesTheSameId(string $method, string $path, int $status): void
    {
        $res = $this->withHeaders(['X-Request-Id' => self::REF, 'Content-Type' => 'application/json'])
            ->withBody('{}')->call($method, $path);
        $body = json_decode($res->getJSON(), true);

        $this->assertSame($status, $res->response()->getStatusCode());
        $this->assertSame(self::REF, $res->response()->getHeaderLine('X-Request-Id'));
        $this->assertSame(self::REF, $body['error']['request_id']);
    }

    public function testMaintenanceThrottleAndHandlerShareTheId(): void
    {
        // 503 maintenance (MaintenanceFilter uses ErrorResponder::make)
        $res = \App\Libraries\ErrorResponder::make(service('response'), 503, 'x');
        $this->assertSame(RequestId::current(), json_decode($res->getJSON(), true)['error']['request_id']);
        $this->assertSame(RequestId::current(), $res->getHeaderLine('X-Request-Id'));

        // 429 throttle response
        $tm = \App\Filters\ThrottleFilter::tooMany(service('response'), 5);
        $this->assertSame(RequestId::current(), json_decode($tm->getJSON(), true)['error']['request_id']);

        // 5xx through the exception handler
        $h = (new \App\Libraries\ApiExceptionHandler())->render(new \RuntimeException('boom'), service('request'), service('response'), 500);
        $this->assertSame(500, $h->getStatusCode());
        $this->assertSame(RequestId::current(), json_decode($h->getJSON(), true)['error']['request_id']);
        $this->assertSame(RequestId::current(), $h->getHeaderLine('X-Request-Id'));
    }

    public function testCorsAllowsAndExposesTheHeaders(): void
    {
        $res = $this->withHeaders(['Origin' => 'http://localhost:5173'])->call('options', 'api/v1/me');
        $allow  = $res->response()->getHeaderLine('Access-Control-Allow-Headers');
        $expose = $res->response()->getHeaderLine('Access-Control-Expose-Headers');
        foreach (['X-Request-Id', 'X-App-Version', 'X-Platform', 'X-Client'] as $h) {
            $this->assertStringContainsString($h, $allow);
        }
        $this->assertStringContainsString('X-Request-Id', $expose);

        $get = $this->withHeaders(['Origin' => 'http://localhost:5173'])->get('api/v1/me');
        $this->assertStringContainsString('X-Platform', $get->response()->getHeaderLine('Access-Control-Allow-Headers'));
        $this->assertStringContainsString('X-Request-Id', $get->response()->getHeaderLine('Access-Control-Expose-Headers'));
    }
}
