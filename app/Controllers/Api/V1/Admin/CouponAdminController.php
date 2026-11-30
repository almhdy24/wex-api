<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Services\CouponService;
use App\Validation\Store\CouponAdminRequest;
use CodeIgniter\HTTP\ResponseInterface;

/** Coupon CRUD (admin only; routes carry the role filter). */
class CouponAdminController extends BaseApiController
{
    protected CouponService $service;

    public function __construct(?CouponService $service = null)
    {
        $this->service = $service ?? new CouponService();
    }

    public function index(): ResponseInterface
    {
        [$page, $perPage] = $this->getPaginationParams();
        $r = $this->service->listAdmin($page, $perPage);

        return $this->respondPaginated($r['items'], $page, $perPage, $r['total'], lang('Store.coupons_list'));
    }

    public function show(string $id): ResponseInterface
    {
        return $this->respondSuccess($this->service->get((int) $id), lang('Store.coupons_list'));
    }

    public function create(): ResponseInterface
    {
        $v = CouponAdminRequest::validated($this->getJsonBody());

        return $this->respondSuccess($this->service->create($v, (int) $this->currentUser()->id), lang('Store.coupon_saved'), 201);
    }

    public function update(string $id): ResponseInterface
    {
        $v = CouponAdminRequest::validated($this->getJsonBody(), true);

        return $this->respondSuccess($this->service->update((int) $id, $v, (int) $this->currentUser()->id), lang('Store.coupon_saved'));
    }

    public function delete(string $id): ResponseInterface
    {
        $this->service->delete((int) $id, (int) $this->currentUser()->id);

        return $this->respondSuccess(null, lang('Store.coupon_deleted'));
    }
}
