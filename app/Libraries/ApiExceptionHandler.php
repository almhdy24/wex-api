<?php

namespace App\Libraries;

use App\Enums\ErrorCode;
use App\Exceptions\ApiException;
use App\Exceptions\TooManyRequestsException;
use CodeIgniter\Debug\ExceptionHandlerInterface;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;
use Throwable;

/**
 * Global Exception Handler for Wex API
 *
 * Catches all unhandled exceptions and formats them into
 * the standard JSON API error envelope.
 */
class ApiExceptionHandler implements ExceptionHandlerInterface
{
    public function handle(
        Throwable $exception,
        RequestInterface $request,
        ResponseInterface $response,
        int $statusCode,
        int $exitCode
    ): void {
        $errors    = null;
        $meta      = null;
        $requestId = RequestId::current();
        $code      = null;
        $drift     = SchemaDrift::missingColumn($exception);

        if ($exception instanceof ApiException) {
            $statusCode = $exception->getStatusCode();
            $message    = $exception->getMessage();
            $errors     = $exception->getErrors();
            $code       = $exception->getErrorCode();

            if ($exception instanceof TooManyRequestsException) {
                $response->setHeader('Retry-After', (string) $exception->getRetryAfter());
            }
        } elseif ($exception instanceof PageNotFoundException) {
            $statusCode = 404;
            $message    = lang('Api.route_not_found');
        } elseif ($drift !== null) {
            // Database behind the code (migrations not applied): say so clearly, log the column.
            $statusCode = 500;
            $code       = ErrorCode::SchemaOutdated;
            $message    = lang('Api.schema_outdated');
            log_message('critical', '[{request_id}] SCHEMA_OUTDATED missing column "{column}": {message}', [
                'request_id' => $requestId,
                'column'     => $drift,
                'message'    => $exception->getMessage(),
            ]);
        } else {
            if ($statusCode < 400 || $statusCode > 599) {
                $statusCode = 500;
            }
            // Never leak raw exception text to users; known classes of cause get a specific message.
            $code    = ErrorCode::fromStatus($statusCode);
            $message = lang($code->messageKey());
        }

        if (ENVIRONMENT !== 'production' && !($exception instanceof ApiException)) {
            $meta = [
                'exception' => get_class($exception),
                'detail'    => $exception->getMessage(),
                'file'      => $exception->getFile(),
                'line'      => $exception->getLine(),
            ];
        }

        // Log the full exception with the request id (server errors as error, client errors as info).
        {
            $level = $statusCode >= 500 ? 'error' : 'info';
            log_message($level, '[{request_id}] [{status}] {class}: {message} in {file}:{line}' . ($statusCode >= 500 ? "\n{trace}" : ''), [
                'request_id' => $requestId,
                'status'     => $statusCode,
                'class'      => get_class($exception),
                'message'    => $exception->getMessage(),
                'file'       => $exception->getFile(),
                'line'       => $exception->getLine(),
                'trace'      => $exception->getTraceAsString(),
            ]);
        }

        $response->setHeader('Content-Type', 'application/json; charset=UTF-8');
        $response->setStatusCode($statusCode);

        $response->setHeader('X-Request-Id', $requestId);
        $payload = ErrorBody::build($code ?? ErrorCode::fromStatus($statusCode), $message, $errors, $requestId, $meta);

        $response->setJSON($payload);

        // After-filters do not run for responses produced here, so apply the same CORS and
        // security headers explicitly (otherwise cross-origin clients see an opaque failure
        // and error pages lose nosniff/frame/CSP protection).
        try {
            (new \App\Filters\CorsFilter())->after($request, $response);
            (new \App\Filters\SecurityHeadersFilter())->after($request, $response);
        } catch (\Throwable) {
            // never let header decoration mask the original error
        }

        $response->send();

        if (ENVIRONMENT !== 'testing') {
            exit($exitCode);
        }
    }
}
