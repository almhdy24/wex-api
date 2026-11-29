<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Applies the after-filter headers (request id, CORS, security) to responses that are built
 * outside the normal filter chain: filter-returned errors and the exception handler.
 */
final class ResponseDecorator
{
    public static function decorate(?RequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $response->setHeader('X-Request-Id', RequestId::current());

        try {
            $request ??= service('request');
            (new \App\Filters\CorsFilter())->after($request, $response);
            (new \App\Filters\SecurityHeadersFilter())->after($request, $response);
        } catch (\Throwable) {
            // header decoration must never mask the original error
        }
        $response->setHeader('X-Request-Id', RequestId::current());

        return $response;
    }
}
