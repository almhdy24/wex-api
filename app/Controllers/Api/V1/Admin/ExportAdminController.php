<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Services\ExportAuditService;
use App\Validation\Admin\ExportLogRequest;
use CodeIgniter\HTTP\ResponseInterface;

class ExportAdminController extends BaseApiController
{
    /** POST /api/v1/admin/exports/log : audit a client-side CSV export (admin and staff). */
    public function log(): ResponseInterface
    {
        $in   = ExportLogRequest::validated($this->getJsonBody(16384));
        $user = $this->currentUser();
        $res  = (new ExportAuditService())->record($user ? (int) $user->id : null, $in['entity'], $in['row_count'], $in['filters'], $this->request->getIPAddress());

        return $this->respondSuccess($res, lang('AdminList.export_logged'), ResponseInterface::HTTP_CREATED);
    }
}
