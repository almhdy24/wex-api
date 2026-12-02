<?php

namespace App\Controllers\Api\V1;

use App\Models\BrandModel;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * BrandController
 *
 * Public endpoints for product brands.
 */
class BrandController extends BaseApiController
{
    protected BrandModel $brandModel;

    public function __construct(?BrandModel $brandModel = null)
    {
        $this->brandModel = $brandModel ?? new BrandModel();
    }

    /**
     * GET /api/v1/brands
     */
    public function index(): ResponseInterface
    {
        $data = $this->brandModel->publicPayload();

        return \App\Libraries\HttpCache::apply($this->request, $this->respondSuccess($data, 'الماركات المتوفرة'), 60, 0, null, true);
    }
}
