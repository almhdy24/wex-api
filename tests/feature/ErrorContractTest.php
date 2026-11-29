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
        $res  = $this->withHeaders(['X-Request-Id' => 'x'])->get('api/v1/me');
        $body = json_decode($res->getJSON(), true);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $body['error']['request_id']);
    }
}
