<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Services\AdminCustomerService;
use App\Validation\Catalog\AdminCursorListRequest;
use CodeIgniter\HTTP\ResponseInterface;

/** GET /admin/customers: read-only customer list for admin and staff (role changes stay under /admin/users). */
final class CustomerAdminController extends BaseApiController
{
    public function index(): ResponseInterface
    {
        $r = (new AdminCustomerService())->list(AdminCursorListRequest::validated($this->request->getGet() ?? []));

        return $this->respondSuccess($r['items'], 'قائمة العملاء', 200, $r['meta']);
    }
}
