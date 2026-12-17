<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1;

use CodeIgniter\HTTP\ResponseInterface;

/**
 * GET /api/v1/health        204, empty body, no auth, NO database access: the app's reachability probe.
 * GET /api/v1/health/status liveness plus one DB round trip, for uptime monitors and load balancers.
 * Neither exposes version, environment, host or error detail (ping stays as the legacy richer check).
 */
class HealthController extends BaseApiController
{
    public function live(): ResponseInterface
    {
        return $this->response->setStatusCode(204)->setBody('')->setHeader('Cache-Control', 'no-store');
    }

    public function index(): ResponseInterface
    {
        $ok = false;
        try {
            $row = \Config\Database::connect()->query('SELECT 1 AS ok')->getRowArray();
            $ok = $row !== null && (int) ($row['ok'] ?? 0) === 1;
        } catch (\Throwable) {
            $ok = false;
        }

        $res = $ok
            ? $this->response->setStatusCode(200)->setJSON(['status' => 'ok'])
            : $this->response->setStatusCode(503)->setJSON(['status' => 'degraded']);

        return $res->setHeader('Cache-Control', 'no-store');
    }
}
