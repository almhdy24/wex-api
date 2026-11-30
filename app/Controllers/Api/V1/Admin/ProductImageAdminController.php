<?php

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationFailedException;
use App\Models\ProductImageModel;
use App\Models\ProductModel;
use App\Services\ImageService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * ProductImageAdminController
 *
 * Administrator operations for product photo uploads, ordering, and deletion.
 */
class ProductImageAdminController extends BaseApiController
{
    protected ProductModel $productModel;
    protected ProductImageModel $imageModel;
    protected ImageService $imageService;

    public function __construct(
        ?ProductModel $productModel = null,
        ?ProductImageModel $imageModel = null,
        ?ImageService $imageService = null
    ) {
        $this->productModel = $productModel ?? new ProductModel();
        $this->imageModel   = $imageModel ?? new ProductImageModel();
        $this->imageService = $imageService ?? new ImageService();
    }

    /**
     * POST /api/v1/admin/products/{id}/images
     *
     * Handles multiple image file uploads.
     */
    public function upload(int $id): ResponseInterface
    {
        $product = $this->productModel->find($id);
        if (!$product) {
            throw new NotFoundException(lang('Api.product_not_found'));
        }

        $json = str_contains((string) $this->request->getHeaderLine('Content-Type'), 'json') ? ($this->request->getJSON(true) ?? []) : [];
        if (is_array($json) && isset($json['media_ids'])) {
            return $this->attachFromLibrary($id, $json['media_ids']);
        }

        $files = $this->request->getFiles();

        if (empty($files) || !isset($files['images'])) {
            throw new ValidationFailedException(['images' => 'يرجى اختيار صورة واحدة على الأقل']);
        }

        $uploadList = is_array($files['images']) ? $files['images'] : [$files['images']];

        $currentCount = $this->imageModel->where('product_id', $id)->countAllResults();
        if ($currentCount + count($uploadList) > 10) {
            throw new ValidationFailedException(['images' => 'الحد الأقصى للصور لكل جهاز هو 10 صور']);
        }

        $hasPrimary = $this->imageModel
            ->where('product_id', $id)
            ->where('is_primary', 1)
            ->countAllResults() > 0;

        $maxSort = (int) $this->imageModel
            ->where('product_id', $id)
            ->selectMax('sort_order')
            ->first()?->sort_order;

        $createdImages = [];
        $now = gmdate('Y-m-d H:i:s');
        $altText = $this->request->getPost('alt');

        foreach ($uploadList as $file) {
            if (!$file->isValid()) {
                continue;
            }

            \App\Services\HostingBudgetService::assertCanStore();
            $stored = $this->imageService->storeProductImage($file);
            \App\Services\HostingBudgetService::noteWritten((int) ($stored['bytes'] ?? 0));

            $isPrimary = !$hasPrimary ? 1 : 0;
            if ($isPrimary) {
                $hasPrimary = true;
            }

            $imgId = $this->imageModel->insert([
                'product_id' => $id,
                'path'       => $stored['path'],
                'thumb_path' => $stored['thumb_path'],
                'card_path'  => $stored['card_path'] ?? null,
                'variants'   => $stored['variants'] ?? null,
                'sort_order' => ++$maxSort,
                'is_primary' => $isPrimary,
                'alt'        => $altText ? (string) $altText : null,
                'created_at' => $now,
            ]);

            $fxPost = $this->request->getPost('focal_x');
            $fyPost = $this->request->getPost('focal_y');
            if (is_numeric($fxPost) && is_numeric($fyPost) && $fxPost >= 0 && $fxPost <= 1 && $fyPost >= 0 && $fyPost <= 1) {
                $this->imageService->applyFocalPoint($this->imageModel->find($imgId), (float) $fxPost, (float) $fyPost);
            }
            $createdImages[] = $this->imageModel->find($imgId);
        }

        return $this->respondCreated($createdImages, lang('Api.image_uploaded'));
    }

    /**
     * PUT /api/v1/admin/products/{id}/images/order
     */
    public function reorder(int $id): ResponseInterface
    {
        $product = $this->productModel->find($id);
        if (!$product) {
            throw new NotFoundException(lang('Api.product_not_found'));
        }

        $body = $this->getJsonBody();
        $orderList = $body['order'] ?? $body;

        if (is_array($orderList)) {
            foreach ($orderList as $index => $item) {
                if (is_numeric($item)) {
                    $this->imageModel
                        ->where('product_id', $id)
                        ->where('id', (int) $item)
                        ->set(['sort_order' => $index + 1])
                        ->update();
                } elseif (is_array($item) && isset($item['id'])) {
                    $sortOrder = isset($item['sort_order']) ? (int) $item['sort_order'] : ($index + 1);
                    $this->imageModel
                        ->where('product_id', $id)
                        ->where('id', (int) $item['id'])
                        ->set(['sort_order' => $sortOrder])
                        ->update();
                }
            }
        }

        $images = $this->imageModel
            ->where('product_id', $id)
            ->orderBy('sort_order', 'ASC')
            ->findAll();

        return $this->respondSuccess($images, 'تم تحديث ترتيب الصور بنجاح');
    }

    /**
     * PATCH /api/v1/admin/products/{id}/images/{imageId}
     */
    public function update(int $id, int $imageId): ResponseInterface
    {
        $image = $this->imageModel->where('product_id', $id)->find($imageId);
        if (!$image) {
            throw new NotFoundException('الصورة غير موجودة');
        }

        $body = $this->getJsonBody();

        // If setting as primary, demote other images for this product
        if (isset($body['is_primary']) && filter_var($body['is_primary'], FILTER_VALIDATE_BOOLEAN)) {
            $this->imageModel
                ->where('product_id', $id)
                ->set(['is_primary' => 0])
                ->update();

            $this->imageModel->update($imageId, ['is_primary' => 1]);
        }

        if (isset($body['alt'])) {
            $this->imageModel->update($imageId, ['alt' => trim((string) $body['alt'])]);
        }

        if (isset($body['sort_order']) && is_numeric($body['sort_order'])) {
            $this->imageModel->update($imageId, ['sort_order' => (int) $body['sort_order']]);
        }

        if (array_key_exists('focal_x', $body) || array_key_exists('focal_y', $body)) {
            $fx = $body['focal_x'] ?? $image->focal_x;
            $fy = $body['focal_y'] ?? $image->focal_y;
            foreach (['focal_x' => $fx, 'focal_y' => $fy] as $k => $v) {
                if ($v !== null && (!is_numeric($v) || $v < 0 || $v > 1)) {
                    throw new ValidationFailedException([$k => 'القيمة بين 0 و 1']);
                }
            }
            $this->imageService->applyFocalPoint($image, $fx === null ? null : (float) $fx, $fy === null ? null : (float) $fy);
        }

        $updated = $this->imageModel->find($imageId);

        return $this->respondSuccess($updated, 'تم تحديث بيانات الصورة');
    }

    /**
     * DELETE /api/v1/admin/products/{id}/images/{imageId}
     */
    public function delete(int $id, int $imageId): ResponseInterface
    {
        $image = $this->imageModel->where('product_id', $id)->find($imageId);
        if (!$image) {
            throw new NotFoundException('الصورة غير موجودة');
        }

        $wasPrimary = (bool) $image->is_primary;

        // Delete files from disk (containment-checked). Library-backed images share files with media_assets: keep them.
        if (empty($image->media_id)) {
            foreach ([$image->path ?? null, $image->thumb_path ?? null, $image->card_path ?? null] as $rel) {
                \App\Services\ImageService::unlinkPublicUpload($rel);
            }
            foreach ((array) json_decode((string) ($image->variants ?? ''), true) as $v) {
                if (is_string($v)) {
                    \App\Services\ImageService::unlinkPublicUpload($v);
                }
            }
        }

        $this->imageModel->delete($imageId);

        // If deleted image was primary, promote next available image
        if ($wasPrimary) {
            $nextImage = $this->imageModel
                ->where('product_id', $id)
                ->orderBy('sort_order', 'ASC')
                ->orderBy('id', 'ASC')
                ->first();

            if ($nextImage) {
                $this->imageModel->update($nextImage->id, ['is_primary' => 1]);
            }
        }

        return $this->respondSuccess(null, lang('Api.image_deleted'));
    }

    /** Attaches library assets (media_ids) as product images: no upload, the files stay shared. */
    private function attachFromLibrary(int $id, mixed $ids): ResponseInterface
    {
        if (!is_array($ids) || $ids === [] || !array_is_list($ids)) {
            throw new ValidationFailedException(['media_ids' => lang('Media.media_invalid')]);
        }
        $current = $this->imageModel->where('product_id', $id)->countAllResults();
        if ($current + count($ids) > 10) {
            throw new ValidationFailedException(['media_ids' => 'الحد الأقصى للصور لكل جهاز هو 10 صور']);
        }
        $media   = new \App\Services\MediaService();
        $assets  = array_map(static fn ($m) => $media->requireLive($m), $ids);
        $primary = $this->imageModel->where('product_id', $id)->where('is_primary', 1)->countAllResults() > 0;
        $sort    = (int) $this->imageModel->where('product_id', $id)->selectMax('sort_order')->first()?->sort_order;
        $out     = [];
        foreach ($assets as $a) {
            $imgId = $this->imageModel->insert([
                'product_id' => $id,
                'media_id'   => (int) $a['id'],
                'path'       => $a['original_path'],
                'thumb_path' => $a['thumb_path'],
                'card_path'  => $a['card_path'],
                'variants'   => $a['variants'],
                'sort_order' => ++$sort,
                'is_primary' => $primary ? 0 : 1,
                'alt'        => $a['alt_ar'],
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $primary = true;
            $out[]   = $this->imageModel->find($imgId);
        }

        return $this->respondCreated($out, lang('Api.image_uploaded'));
    }
}
