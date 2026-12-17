<?php

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Exceptions\ValidationFailedException;
use App\Models\ProductModel;
use App\Presenters\AdminProductPresenter;
use App\Services\ProductService;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Wex;

/**
 * ProductAdminController
 *
 * Administrator operations for products, stock, and accessory links.
 */
class ProductAdminController extends BaseApiController
{
    protected ProductService $productService;
    protected ProductModel $productModel;

    public function __construct(
        ?ProductService $productService = null,
        ?ProductModel $productModel = null
    ) {
        $this->productService = $productService ?? new ProductService();
        $this->productModel   = $productModel ?? new ProductModel();
    }

    /**
     * GET /api/v1/admin/products
     */
    /** GET /admin/products/counts — tab badges for the product list. */
    public function counts(): ResponseInterface
    {
        return $this->respondSuccess($this->productService->adminCounts(), 'أعداد المنتجات');
    }

    public function index(): ResponseInterface
    {
        [$page, $perPage] = $this->getPaginationParams();

        $filters = [];
        foreach (['type', 'category_id', 'is_active', 'q', 'subcategory', 'needs_review', 'is_draft', 'out_of_stock', 'stock', 'condition', 'brand_id', 'status', 'sort'] as $key) {
            $val = $this->request->getGet($key);
            if ($val !== null && $val !== '') {
                $filters[$key] = $val;
            }
        }

        if (isset($filters['status']) && !in_array($filters['status'], ['published', 'draft', 'archived', 'hidden', 'out'], true)) {
            throw new ValidationFailedException(['status' => lang('AdminList.status_invalid')]);
        }

        if (isset($filters['stock']) && !in_array($filters['stock'], [Wex::STOCK_STATUS_IN_STOCK, Wex::STOCK_STATUS_LOW_STOCK, Wex::STOCK_STATUS_OUT_OF_STOCK], true)) {
            throw new ValidationFailedException(['stock' => lang('AdminList.status_invalid')]);
        }

        $result = $this->productService->listAdminProducts($filters, $page, $perPage);
        $presentedItems = AdminProductPresenter::presentCollection($result['items']);
        // The admin list had no image at all: every row showed a placeholder. One preloaded
        // query, same shape as the public list's `image`.
        $images = $this->productService->primaryImagesFor(array_map(static fn ($i) => (int) $i['id'], $presentedItems));
        foreach ($presentedItems as &$item) {
            $img = $images[(int) $item['id']] ?? null;
            $item['image'] = $img ? ['path' => $img->path, 'thumb_path' => $img->thumb_path] : null;
        }
        unset($item);

        // meta.status_counts: totals per status for the tab badges, unaffected by the current filters
        return $this->respondSuccess(
            $presentedItems,
            'قائمة الأجهزة (إدارة)',
            200,
            \App\Libraries\ApiResponse::pagination($page, $perPage, $result['total']) + [
                'status_counts' => $this->productService->adminStatusCounts(),
                'low_stock_threshold' => $result['low_stock_threshold'],
            ]
        );
    }

    /**
     * POST /api/v1/admin/products
     */
    public function create(): ResponseInterface
    {
        $body = $this->getJsonBody();
        $product = $this->productService->createProduct($body);
        $this->audit('product_created', (int) $product->id, ['after' => $product->toArray()]);

        return $this->respondCreated(AdminProductPresenter::present($product), lang('Api.product_created'));
    }

    /**
     * GET /api/v1/admin/products/{id}
     */
    public function show(int $id): ResponseInterface
    {
        $product = $this->productModel->find($id);
        if (!$product) {
            return $this->respondError(lang('Api.product_not_found'), 404);
        }

        $images = (new \App\Models\ProductImageModel())->where('product_id', $id)
            ->orderBy('is_primary', 'DESC')->orderBy('sort_order', 'ASC')->orderBy('id', 'ASC')->findAll();

        return $this->respondSuccess(AdminProductPresenter::presentDetail($product, $images), 'بيانات الجهاز');
    }

    /**
     * PATCH /api/v1/admin/products/{id}
     */
    public function update(int $id): ResponseInterface
    {
        $body   = $this->getJsonBody();
        $before = $this->productModel->find($id);
        $product = $this->productService->updateProduct($id, $body);
        $this->audit('product_updated', $id, $this->diff($before ? $before->toArray() : [], $product->toArray()));

        return $this->respondSuccess(AdminProductPresenter::present($product), lang('Api.product_updated'));
    }

    /**
     * DELETE /api/v1/admin/products/{id}
     */
    public function delete(int $id): ResponseInterface
    {
        $this->productService->deleteProduct($id);
        $this->audit('product_deleted', $id, []);

        return $this->respondSuccess(null, lang('Api.product_deleted'));
    }

    /**
     * POST /api/v1/admin/products/{id}/restore — undo a delete.
     */
    public function restore(int $id): ResponseInterface
    {
        $product = $this->productService->restoreProduct($id);
        $this->audit('product_restored', $id, []);

        return $this->respondSuccess(AdminProductPresenter::present($product), 'أُعيد المنتج');
    }

    /**
     * PATCH /api/v1/admin/products/{id}/stock
     */
    public function updateStock(int $id): ResponseInterface
    {
        $body = $this->getJsonBody();

        if (!isset($body['stock_quantity']) || !is_numeric($body['stock_quantity'])) {
            throw new ValidationFailedException(['stock_quantity' => 'الكمية مطلوبة ويجب أن تكون رقمًا']);
        }

        $before  = $this->productModel->find($id);
        $product = $this->productService->updateStock($id, (int) $body['stock_quantity']);
        $this->audit('product_stock_updated', $id, [
            'from' => $before ? (int) $before->stock_quantity : null,
            'to'   => (int) $product->stock_quantity,
        ]);

        return $this->respondSuccess(AdminProductPresenter::present($product), 'حُدّثت كمية المخزون.');
    }

    /**
     * POST /api/v1/admin/products/{id}/accessories
     */
    public function linkAccessory(int $id): ResponseInterface
    {
        $body = $this->getJsonBody();

        if (empty($body['accessory_id']) || !is_numeric($body['accessory_id'])) {
            throw new ValidationFailedException(['accessory_id' => 'معرف الإكسسوار مطلوب']);
        }

        $this->productService->linkAccessory($id, (int) $body['accessory_id']);
        $this->audit('product_accessory_linked', $id, ['accessory_id' => (int) $body['accessory_id']]);

        return $this->respondSuccess(null, 'رُبط الإكسسوار بالجهاز.');
    }

    /**
     * DELETE /api/v1/admin/products/{id}/accessories/{accessory_id}
     */
    public function unlinkAccessory(int $id, int $accessoryId): ResponseInterface
    {
        $this->productService->unlinkAccessory($id, $accessoryId);
        $this->audit('product_accessory_unlinked', $id, ['accessory_id' => $accessoryId]);

        return $this->respondSuccess(null, 'فُكّ ارتباط الإكسسوار.');
    }

    /**
     * @param array<string, mixed> $details
     */
    private function audit(string $action, int $productId, array $details): void
    {
        try {
            $user = $this->currentUser();
            (new \App\Services\AuditLogService())->log(
                $user ? (int) $user->id : null,
                $action,
                'product',
                $productId,
                $details,
                $this->request->getIPAddress()
            );
        } catch (\Throwable $e) {
            log_message('error', 'Audit log write failed for {action}: {msg}', ['action' => $action, 'msg' => $e->getMessage()]);
        }
    }

    /**
     * @return array{changes: array<string, array{from: mixed, to: mixed}>}
     */
    private function diff(array $before, array $after): array
    {
        $changes = [];
        foreach ($after as $key => $value) {
            if ($key === 'updated_at') {
                continue;
            }
            $old = $before[$key] ?? null;
            if ((string) json_encode($old) !== (string) json_encode($value)) {
                $changes[$key] = ['from' => $old, 'to' => $value];
            }
        }

        return ['changes' => $changes];
    }
}
