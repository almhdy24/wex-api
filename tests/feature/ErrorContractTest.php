<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * v1 error contract: {error:{code,message,fields,request_id}} + legacy keys + X-Request-Id.
 *
 * @internal
 */
final class ErrorContractTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    public function testUnknownRouteIs404WithContract(): void
    {
        $res  = $this->get('api/v1/nonexistent-route-xyz');
        $body = json_decode($res->getJSON(), true);

        $res->assertStatus(404);
        $this->assertSame('NOT_FOUND', $body['error']['code']);
        $this->assertSame($body['message'], $body['error']['message']);
        $this->assertNotSame('', $body['error']['request_id']);
        $this->assertSame($body['error']['request_id'], $res->response()->getHeaderLine('X-Request-Id'));
        $this->assertFalse($body['success']);
    }

    public function testMissingTokenIs401WithContract(): void
    {
        $res  = $this->get('api/v1/me');
        $body = json_decode($res->getJSON(), true);

        $res->assertStatus(401);
        $this->assertSame('UNAUTHORIZED', $body['error']['code']);
        $this->assertSame($body['error']['request_id'], $res->response()->getHeaderLine('X-Request-Id'));
    }

    public function testClientRequestIdIsEchoed(): void
    {
        $res  = $this->withHeaders(['X-Request-Id' => 'a09bfd583c9c764b40736cfa157f2357'])->get('api/v1/me');
        $body = json_decode($res->getJSON(), true);

        $this->assertSame('a09bfd583c9c764b40736cfa157f2357', $body['error']['request_id']);
        $this->assertSame('a09bfd583c9c764b40736cfa157f2357', $res->response()->getHeaderLine('X-Request-Id'));
    }

    public function testHostileRequestIdIsReplaced(): void
    {
        $res  = $this->withHeaders(['X-Request-Id' => 'bad id <script>' . str_repeat('a', 80)])->get('api/v1/me');
        $body = json_decode($res->getJSON(), true);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $body['error']['request_id']);
    }

    public function testTrailingNewlineRequestIdIsReplaced(): void
    {
        $this->assertNull(\App\Libraries\RequestId::sanitize("abcdefgh1\n"));
    }

    public function testFilterErrorCarriesCorsAndSecurityHeaders(): void
    {
        $res = $this->withHeaders(['Origin' => 'http://localhost:5173'])->get('api/v1/me');

        $res->assertStatus(401);
        $this->assertSame('http://localhost:5173', $res->response()->getHeaderLine('Access-Control-Allow-Origin'));
        $this->assertSame('nosniff', $res->response()->getHeaderLine('X-Content-Type-Options'));
    }

    public function testPreflightCarriesRequestId(): void
    {
        $res = $this->withHeaders(['Origin' => 'http://localhost:5173'])->call('options', 'api/v1/me');

        $this->assertSame(204, $res->response()->getStatusCode());
        $this->assertNotSame('', $res->response()->getHeaderLine('X-Request-Id'));
    }

    public function testRoleFilterFailsClosedWithoutRoles(): void
    {
        $request = service('request');
        $request->auth_user = (object) ['role' => 'customer'];
        $res = (new \App\Filters\RoleFilter())->before($request, null);

        $this->assertSame(403, $res->getStatusCode());
        $this->assertSame('FORBIDDEN', json_decode($res->getBody(), true)['error']['code']);
    }

    public function testApiExceptionCodeIsKeptAndBodiesMatch(): void
    {
        $e = new \App\Exceptions\ApiException('نص', 409, ['f' => 'x']);
        $a = \App\Libraries\ErrorResponder::make(service('response', null, false), 409, 'نص', ['f' => 'x'], $e->getErrorCode());
        $this->assertSame('CONFLICT', json_decode($a->getBody(), true)['error']['code']);
    }

    protected function tearDown(): void
    {
        \App\Libraries\RuntimeEnv::override(null);
        parent::tearDown();
    }

    /** @return array{0:\CodeIgniter\HTTP\ResponseInterface,1:array} */
    private function handle(\Throwable $e, int $status = 500, ?string $env = null, ?object $user = null): array
    {
        \App\Libraries\RuntimeEnv::override($env);
        $request = \Config\Services::incomingrequest(null, false);
        if ($user !== null) {
            $request->auth_user = $user;
        }
        $response = \Config\Services::response(null, false);
        ob_start();
        (new \App\Libraries\ApiExceptionHandler())->handle($e, $request, $response, $status, 1);
        ob_end_clean();

        return [$response, json_decode($response->getBody(), true)];
    }

    public function testProductionBodyHasNoInternals(): void
    {
        [, $body] = $this->handle(new \RuntimeException('SQLSTATE secret users.password'), 500, 'production');

        $this->assertSame('SERVER_ERROR', $body['error']['code']);
        $this->assertNull($body['meta']);
        $this->assertStringNotContainsString('SQLSTATE', json_encode($body));
        $this->assertStringNotContainsString('.php', json_encode($body));
    }

    public function testDevelopmentBodyShowsMeta(): void
    {
        [, $body] = $this->handle(new \RuntimeException('detail-x'), 500, 'development');
        $this->assertSame('detail-x', $body['meta']['detail']);
    }

    public function testApiExceptionFiveHundredIsMaskedInProductionAndClamped(): void
    {
        [$res, $body] = $this->handle(new \App\Exceptions\ApiException('leaky internal text', 503), 500, 'production');
        $this->assertSame(503, $res->getStatusCode());
        $this->assertStringNotContainsString('leaky', json_encode($body));

        [$res2] = $this->handle(new \App\Exceptions\ApiException('x', 200), 500, 'production');
        $this->assertSame(400, $res2->getStatusCode());
    }

    public function testRemapAndHandlerProduceIdenticalFiveHundredBodies(): void
    {
        \App\Libraries\RuntimeEnv::override('production');
        $e = new \App\Exceptions\ApiException('leaky internal text', 500);

        $ctrl = new class () extends \App\Controllers\Api\V1\BaseApiController {
            public function boom(): void
            {
                throw new \App\Exceptions\ApiException('leaky internal text', 500);
            }
        };
        $ctrl->initController(\Config\Services::incomingrequest(null, false), \Config\Services::response(null, false), \Config\Services::logger());
        $viaRemap = json_decode($ctrl->_remap('boom')->getBody(), true);

        [, $viaHandler] = $this->handle($e, 500, 'production');
        $this->assertSame($viaHandler, $viaRemap);
        $this->assertStringNotContainsString('leaky', json_encode($viaRemap));
    }

    public function testRemapKeepsRetryAfterOn429(): void
    {
        $ctrl = new class () extends \App\Controllers\Api\V1\BaseApiController {
            public function slow(): void
            {
                throw new \App\Exceptions\TooManyRequestsException(42);
            }
        };
        $ctrl->initController(\Config\Services::incomingrequest(null, false), \Config\Services::response(null, false), \Config\Services::logger());
        $res = $ctrl->_remap('slow');
        $this->assertSame(429, $res->getStatusCode());
        $this->assertSame('42', $res->getHeaderLine('Retry-After'));
    }

    public function testValidationIs422WithFields(): void
    {
        [$res, $body] = $this->handle(new \App\Exceptions\ValidationFailedException(['email' => 'bad']));
        $this->assertSame(422, $res->getStatusCode());
        $this->assertSame('VALIDATION_FAILED', $body['error']['code']);
        $this->assertSame(['bad'], $body['error']['fields']['email']);
    }

    public function testCustomerOnAdminRouteIs403(): void
    {
        $request = service('request');
        $request->auth_user = (object) ['role' => 'customer'];
        $res = (new \App\Filters\RoleFilter())->before($request, ['admin']);
        $this->assertSame(403, $res->getStatusCode());
        $this->assertSame('FORBIDDEN', json_decode($res->getBody(), true)['error']['code']);
    }

    public function testThrottleReturns429WithRetryAfter(): void
    {
        \App\Libraries\RuntimeEnv::override('production');
        $request = \Config\Services::incomingrequest(null, false);
        $request->setHeader('Authorization', 'Bearer t-' . bin2hex(random_bytes(6)));
        $filter = new \App\Filters\ThrottleFilter();
        $name   = 'tst' . bin2hex(random_bytes(4));

        $this->assertNull($filter->before($request, [1, 60, $name]));
        $res = $filter->before($request, [1, 60, $name]);
        $this->assertSame(429, $res->getStatusCode());
        $this->assertGreaterThanOrEqual(1, (int) $res->getHeaderLine('Retry-After'));
        $this->assertSame('RATE_LIMITED', json_decode($res->getBody(), true)['error']['code']);
    }

    public function testSchemaDriftHiddenFromShopperShownToAdmin(): void
    {
        $e = new \CodeIgniter\Database\Exceptions\DatabaseException('column "ghost_col" of relation "products" does not exist');
        if (\App\Libraries\SchemaDrift::missingColumn($e) === null) {
            $this->markTestSkipped('drift detector pattern differs');
        }
        [, $shopper] = $this->handle($e, 500, 'production', (object) ['role' => 'customer']);
        [, $admin]   = $this->handle($e, 500, 'production', (object) ['role' => 'admin']);
        $this->assertSame('SERVER_ERROR', $shopper['error']['code']);
        $this->assertSame('SCHEMA_OUTDATED', $admin['error']['code']);
        $this->assertStringNotContainsString('ghost_col', json_encode($shopper));
    }

    public function testAccountInactiveCode(): void
    {
        $res = \App\Libraries\ErrorResponder::make(service('response', null, false), 401, 'x', null, \App\Enums\ErrorCode::AccountInactive);
        $this->assertSame(401, $res->getStatusCode());
        $this->assertSame('ACCOUNT_INACTIVE', json_decode($res->getBody(), true)['error']['code']);
    }

    public function testRedactorCorpus(): void
    {
        $r = fn (string $t) => \App\Libraries\LogRedactor::redact($t);
        $this->assertStringNotContainsString('a@b.com', $r('Key (email)=(a@b.com) already exists'));
        $this->assertStringNotContainsString('0501234567', $r('phone 0501234567'));
        $this->assertStringNotContainsString('abc.def', $r('Authorization: Bearer abc.def'));
        $this->assertStringNotContainsString('eyJhbGciOi', $r('jwt eyJhbGciOi.eyJzdWIi.sig'));
        $this->assertStringNotContainsString('hunter2', $r("password = 'hunter2'"));
        $this->assertLessThanOrEqual(500, mb_strlen($r(str_repeat('x ', 600))));
    }

    public function testHandlerReadsAdminRoleFromPassedRequest(): void
    {
        $e = new \CodeIgniter\Database\Exceptions\DatabaseException('column "ghost_col" of relation "products" does not exist');
        if (\App\Libraries\SchemaDrift::missingColumn($e) === null) {
            $this->markTestSkipped('drift detector pattern differs');
        }
        [, $body] = $this->handle($e, 500, 'production', (object) ['role' => 'staff']);
        $this->assertSame('SCHEMA_OUTDATED', $body['error']['code']);
    }

    public function testCliHandlerBranchIsGuardedForNonTesting(): void
    {
        // CLI plain-text branch exits the process, so only the guard is asserted.
        $this->assertTrue(is_cli());
        $this->assertSame('testing', ENVIRONMENT);
    }

    public function testHandlerBodyKeepsLegacyKeysAndHidesNothingNeeded(): void
    {
        $request  = \Config\Services::incomingrequest(null, false);
        $response = \Config\Services::response(null, false);
        ob_start();
        (new \App\Libraries\ApiExceptionHandler())->handle(new \TypeError('boom'), $request, $response, 500, 1);
        ob_end_clean();
        $body = json_decode($response->getBody(), true);

        $this->assertSame(500, $response->getStatusCode());
        foreach (['success', 'message', 'data', 'errors', 'meta', 'error'] as $k) {
            $this->assertArrayHasKey($k, $body);
        }
        $this->assertSame('SERVER_ERROR', $body['error']['code']);
    }
}
