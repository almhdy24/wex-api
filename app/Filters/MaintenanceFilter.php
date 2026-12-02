<?php

declare(strict_types=1);

namespace App\Filters;

use App\Enums\ErrorCode;
use App\Libraries\ErrorResponder;
use App\Libraries\Maintenance;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;

/**
 * Maintenance mode: 503 + Retry-After: 60 + the JSON error contract (SERVICE_UNAVAILABLE) with a Fusha message,
 * so clients show "server busy" and retry. File checks only (no database), /health included.
 */
class MaintenanceFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (strtoupper($request->getMethod()) === 'OPTIONS' || !Maintenance::active()) {
            return null;
        }
        if (Maintenance::isExempt($request->getUri()->getPath())) {
            return null;
        }

        return ErrorResponder::make(Services::response(), 503, lang('Api.maintenance'), null, ErrorCode::ServiceUnavailable)
            ->setHeader('Retry-After', (string) Maintenance::RETRY_AFTER)
            ->setHeader('Cache-Control', 'no-store');
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return $response;
    }
}
