<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Services\EmailAdminService;
use CodeIgniter\HTTP\ResponseInterface;

/** Email quota status and test mail (admin only). Logic lives in EmailAdminService. */
class EmailAdminController extends BaseApiController
{
    /** GET /api/v1/admin/email/status */
    public function status(): ResponseInterface
    {
        return $this->respondSuccess((new EmailAdminService())->status(), lang('Email.status_title'));
    }

    /** POST /api/v1/admin/email/test */
    public function test(): ResponseInterface
    {
        $result = (new EmailAdminService())->sendTest($this->currentUser(), $this->request->getIPAddress());

        return $this->respondSuccess($result, lang('Email.test_sent'));
    }
}
