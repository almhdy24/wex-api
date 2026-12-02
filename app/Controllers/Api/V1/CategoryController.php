<?php

namespace App\Controllers\Api\V1;

use App\Models\CategoryModel;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * CategoryController
 *
 * Public endpoints for product categories.
 */
class CategoryController extends BaseApiController
{
    protected CategoryModel $categoryModel;

    public function __construct(?CategoryModel $categoryModel = null)
    {
        $this->categoryModel = $categoryModel ?? new CategoryModel();
    }

    /**
     * GET /api/v1/categories
     */
    public function index(): ResponseInterface
    {
        $data = $this->categoryModel->publicPayload();

        return \App\Libraries\HttpCache::apply($this->request, $this->respondSuccess($data, 'فئات المنتجات'), 60, 0, null, true);
    }
}
