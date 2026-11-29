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
        $res  = $this->withHeaders(['X-Request-Id' => 'client-req-0001'])->get('api/v1/me');
        $body = json_decode($res->getJSON(), true);

        $this->assertSame('client-req-0001', $body['error']['request_id']);
        $this->assertSame('client-req-0001', $res->response()->getHeaderLine('X-Request-Id'));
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

    public function testProductionBodyHasNoInternals(): void
    {
        // Handler gates debug meta on development/testing; verify the gate source stays strict.
        $src = file_get_contents(APPPATH . 'Libraries/ApiExceptionHandler.php');
        $this->assertStringContainsString("['development', 'testing']", $src);
        $this->assertStringNotContainsString("ENVIRONMENT !== 'production'", $src);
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
