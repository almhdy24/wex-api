<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Services\AdminAlertDemandService;
use App\Validation\Catalog\AdminCursorListRequest;
use CodeIgniter\HTTP\ResponseInterface;

/** GET /admin/alerts: how many customers wait for each product (admin and staff, read-only, no personal data). */
final class AlertAdminController extends BaseApiController
{
    public function index(): ResponseInterface
    {
        $r = (new AdminAlertDemandService())->list(AdminCursorListRequest::validated($this->request->getGet() ?? []));

        return $this->respondSuccess($r['items'], 'طلب العملاء على المنتجات', 200, $r['meta']);
    }
}
