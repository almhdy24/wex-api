<?php

namespace App\Libraries;

use App\Enums\ErrorCode;
use App\Exceptions\ApiException;
use App\Exceptions\TooManyRequestsException;
use CodeIgniter\Debug\ExceptionHandlerInterface;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

/**
 * Global Exception Handler for Wex API: formats every unhandled exception into the
 * standard error body. Never leaks internals outside development/testing.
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
        if (is_cli() && ENVIRONMENT !== 'testing') {
            // CLI (spark, cron): plain text on stderr, not an HTTP body.
            fwrite(STDERR, get_class($exception) . ': ' . LogRedactor::redact($exception->getMessage()) . ' in '
                . $exception->getFile() . ':' . $exception->getLine() . "\n");
            exit($exitCode);
        }

        try {
            $this->render($exception, $request, $response, $statusCode)->send();
        } catch (Throwable $fault) {
            $this->fallback($response);
        }

        if (ENVIRONMENT !== 'testing') {
            exit($exitCode);
        }
    }

    /**
     * Single error-formatting path (also used by BaseApiController::_remap): clamps status,
     * masks 5xx, logs, and returns the unsent response.
     */
    public function render(Throwable $exception, RequestInterface $request, ResponseInterface $response, int $statusCode): ResponseInterface
    {
        $errors    = null;
        $meta      = null;
        $requestId = RequestId::current();
        $code      = null;
        $isDebug   = in_array(RuntimeEnv::name(), ['development', 'testing'], true);
        if (DatabaseCapacity::exhausted($exception)) {
            // Keep this path file-only. Writing error_events would need another connection.
            log_message('error', '[{request_id}] [503] Database or catalog capacity reached', ['request_id' => $requestId]);
            $body = ErrorBody::build(ErrorCode::ServiceUnavailable, lang('Api.server_busy'), null, $requestId);
            $response->setStatusCode(503)->setJSON($body)
                ->setHeader('Retry-After', (string) DatabaseCapacity::RETRY_SECONDS)
                ->setHeader('Cache-Control', 'no-store');
            return ResponseDecorator::decorate($request, $response);
        }
        $drift     = SchemaDrift::missingColumn($exception);

        if ($exception instanceof ApiException) {
            $statusCode = min(599, max(400, $exception->getStatusCode()));
            $errors     = $exception->getErrors();
            $code       = $exception->getErrorCode();
            $message    = $exception->getMessage();
            if ($statusCode >= 500 && !$isDebug && $code !== ErrorCode::MailUnavailable) {
                $message = lang(ErrorCode::fromStatus($statusCode)->messageKey());
            }

            if ($exception instanceof TooManyRequestsException) {
                $response->setHeader('Retry-After', (string) $exception->getRetryAfter());
            }
        } elseif ($exception instanceof PageNotFoundException) {
            $statusCode = 404;
            $message    = lang('Api.route_not_found');
        } elseif ($drift !== null) {
            $statusCode = 500;
            // Only admin/staff learn the cause; shoppers get the generic server error.
            $role = ($request->auth_user ?? service('request')->auth_user ?? null)?->role ?? null;
            if (in_array($role, ['admin', 'staff'], true)) {
                $code    = ErrorCode::SchemaOutdated;
                $message = lang('Api.schema_outdated_admin');
            } else {
                $code    = ErrorCode::ServerError;
                $message = lang('Api.schema_outdated');
            }
            log_message('critical', '[{request_id}] SCHEMA_OUTDATED missing column "{column}"', [
                'request_id' => $requestId,
                'column'     => $drift,
            ]);
        } else {
            if ($statusCode < 400 || $statusCode > 599) {
                $statusCode = 500;
            }
            $code    = ErrorCode::fromStatus($statusCode);
            $message = lang($code->messageKey());
        }

        if ($isDebug && !($exception instanceof ApiException)) {
            $meta = [
                'exception' => get_class($exception),
                'detail'    => $exception->getMessage(),
                'file'      => $exception->getFile(),
                'line'      => $exception->getLine(),
            ];
        }

        // Log class + location + redacted message (raw text can hold SQL with bound values / PII).
        $level = $statusCode >= 500 ? 'error' : 'info';
        log_message($level, '[{request_id}] [{status}] {class}: {message} in {file}:{line}', [
            'request_id' => $requestId,
            'status'     => $statusCode,
            'class'      => get_class($exception),
            'message'    => LogRedactor::redact($exception->getMessage()),
            'file'       => $exception->getFile(),
            'line'       => $exception->getLine(),
        ]);

        (new \App\Services\ErrorEventService())->record($request, $statusCode, $exception); // never throws

        $response->setStatusCode($statusCode);
        $response->setHeader('Content-Type', 'application/json; charset=UTF-8');
        $response->setJSON(ErrorBody::build($code ?? ErrorCode::fromStatus($statusCode), $message, $errors, $requestId, $meta));

        return ResponseDecorator::decorate($request, $response);
    }

    /** Last resort when building the normal body failed: static JSON that still carries the request id. */
    private function fallback(ResponseInterface $response): void
    {
        try {
            $rid = RequestId::current();
        } catch (Throwable) {
            $rid = 'unknown';
        }
        $msg  = 'حدث خطأ غير متوقع. حاول مرة أخرى بعد قليل.';
        $json = json_encode([
            'success' => false, 'message' => $msg, 'data' => null, 'errors' => null, 'meta' => null,
            'error'   => ['code' => 'SERVER_ERROR', 'message' => $msg, 'fields' => new \stdClass(), 'request_id' => $rid],
        ], JSON_UNESCAPED_UNICODE) ?: '{"success":false}';

        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=UTF-8');
            header('X-Request-Id: ' . preg_replace('/[^A-Za-z0-9._-]/', '', $rid));
        }
        echo $json;
    }
}
