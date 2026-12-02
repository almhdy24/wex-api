<?php

namespace App\Controllers\Api\V1;

use App\Services\PromotionService;
use CodeIgniter\HTTP\ResponseInterface;

class PromotionController extends BaseApiController
{
    protected PromotionService $service;

    public function __construct(?PromotionService $service = null)
    {
        $this->service = $service ?? new PromotionService();
    }

    /** GET /api/v1/promotions?placement=&platform= (active only, cached 60s by clients/proxies). */
    public function index(): ResponseInterface
    {
        $placement = (string) $this->request->getGet('placement');
        $platform  = (string) $this->request->getGet('platform');
        $data = $this->service->listActive($placement ?: null, $platform ?: null);

        return \App\Libraries\HttpCache::apply($this->request, $this->respondSuccess($data, 'العروض'), 60, 0, null, true);
    }

    /** POST /api/v1/promotions/{id}/events {type: view|click} */
    public function event(int $id): ResponseInterface
    {
        $body = $this->request->getJSON(true) ?? [];
        $this->service->recordEvent($id, (string) ($body['type'] ?? ''));

        return $this->respondSuccess(null, 'تم التسجيل');
    }
}
