<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Enums\ErrorCode;
use CodeIgniter\HTTP\ResponseInterface;

/** Builds contract-conformant error responses outside the exception handler (filters, controllers). */
final class ErrorResponder
{
    public static function make(
        ResponseInterface $response,
        int $status,
        string $message,
        ?array $errors = null,
        ?ErrorCode $code = null,
        ?array $meta = null,
    ): ResponseInterface {
        $requestId = RequestId::current();
        (new \App\Services\ErrorEventService())->record(service('request'), $status, null, $message); // never throws
        $body = ErrorBody::build($code ?? ErrorCode::fromStatus($status), $message, $errors, $requestId, $meta);

        $response
            ->setStatusCode($status)
            ->setHeader('Content-Type', 'application/json; charset=UTF-8')
            ->setJSON($body);

        return ResponseDecorator::decorate(null, $response);
    }
}
