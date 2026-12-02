<?php

declare(strict_types=1);

namespace App\Filters;

use App\Libraries\RequestId;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

class RequestIdFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        RequestId::reset();
        \App\Services\ErrorEventService::resetRequest();
        $id = RequestId::sanitize($request->getHeaderLine('X-Request-Id')) ?? RequestId::generate();
        RequestId::set($id);
        $request->setHeader('X-Request-Id', $id);

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        $response->setHeader('X-Request-Id', RequestId::current());

        return $response;
    }
}
