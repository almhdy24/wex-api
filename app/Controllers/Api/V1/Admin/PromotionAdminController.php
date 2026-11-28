<?php

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Exceptions\ValidationFailedException;
use App\Services\PromotionService;
use CodeIgniter\HTTP\ResponseInterface;

class PromotionAdminController extends BaseApiController
{
    protected PromotionService $service;

    public function __construct(?PromotionService $service = null)
    {
        $this->service = $service ?? new PromotionService();
    }

    private function body(): array
    {
        return $this->request->getJSON(true) ?? $this->request->getPost() ?? [];
    }

    public function index(): ResponseInterface
    {
        return $this->respondSuccess($this->service->listAdmin(), 'العروض والإعلانات');
    }

    public function show(int $id): ResponseInterface
    {
        return $this->respondSuccess($this->service->get($id));
    }

    public function create(): ResponseInterface
    {
        return $this->respondSuccess($this->service->create($this->body()), 'تم إنشاء العرض', 201);
    }

    public function update(int $id): ResponseInterface
    {
        return $this->respondSuccess($this->service->update($id, $this->body()), 'تم تحديث العرض');
    }

    public function toggle(int $id): ResponseInterface
    {
        return $this->respondSuccess($this->service->toggle($id), 'تم تغيير حالة العرض');
    }

    public function duplicate(int $id): ResponseInterface
    {
        return $this->respondSuccess($this->service->duplicate($id), 'تم نسخ العرض، وهو متوقف حتى تفعّله', 201);
    }

    public function delete(int $id): ResponseInterface
    {
        $this->service->delete($id);

        return $this->respondSuccess(null, 'تم حذف العرض');
    }

    /** POST /admin/promotions/{id}/image (multipart: image) */
    public function image(int $id): ResponseInterface
    {
        $file = $this->request->getFile('image');
        if (!$file || !$file->isValid()) {
            throw new ValidationFailedException(['image' => 'اختر صورة بصيغة jpg أو png أو webp']);
        }

        return $this->respondSuccess($this->service->setImage($id, $file), 'تم رفع الصورة');
    }
}
