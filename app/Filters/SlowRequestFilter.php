<?php

declare(strict_types=1);

namespace App\Filters;

use App\Services\SlowRequestStats;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/** After-filter: records requests slower than 800 ms by route template (no DB, nothing for fast requests). */
class SlowRequestFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        $start = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? 0);
        if ($start > 0) {
            $ms = (microtime(true) - $start) * 1000;
            if ($ms > SlowRequestStats::THRESHOLD_MS) {
                $route = null;
                try {
                    $m = \Config\Services::router()->getMatchedRoute();
                    $route = is_array($m) ? (string) $m[0] : null;
                } catch (\Throwable) {
                    $route = null;
                }
                $route = $route ?: preg_replace('#/[0-9]+(?=/|$)#', '/{n}', trim($request->getUri()->getPath(), '/'));
                SlowRequestStats::record(strtoupper($request->getMethod()) . ' ' . $route, $ms);
            }
        }

        return $response;
    }
}
