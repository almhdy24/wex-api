<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Services\HostingBudgetService;
use CodeIgniter\HTTP\ResponseInterface;

class HostingAdminController extends BaseApiController
{
    /** GET /api/v1/admin/hosting/status */
    public function status(): ResponseInterface
    {
        return $this->respondSuccess((new HostingBudgetService())->status(), lang('Hosting.status_title'));
    }
}
