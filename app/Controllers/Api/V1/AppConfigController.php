<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1;

use App\Libraries\HttpCache;
use App\Services\AppConfigService;
use CodeIgniter\HTTP\ResponseInterface;

/** Public client configuration (version gate, maintenance, hours, flags, policy links). */
class AppConfigController extends BaseApiController
{
    /** GET /api/v1/app-config */
    public function index(): ResponseInterface
    {
        $res = $this->respondSuccess((new AppConfigService())->build(), lang('Store.app_config'));

        return HttpCache::apply($this->request, $res, 60, 300);
    }
}
