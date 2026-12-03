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

    /** GET /api/v1/promotions?placement=&platform= (active only, revalidated on every request: ETag + max-age=0). */
    public function index(): ResponseInterface
    {
        $placement = (string) $this->request->getGet('placement');
        $platform  = (string) $this->request->getGet('platform');
        $data = $this->service->listActive($placement ?: null, $platform ?: null);

        $version = PromotionService::version();
        $res     = $this->respondSuccess($data, 'العروض', 200, ['promotions_version' => $version]);
        // max-age=0 + revalidate: a saved banner shows on the next request. The validator mixes the write version with the body digest.
        $etag = substr(md5($version . ':' . md5((string) $res->getBody())), 0, 24);

        return \App\Libraries\HttpCache::apply($this->request, $res, 0, 0, $etag, true);
    }

    /** POST /api/v1/promotions/{id}/events {type: view|click} */
    public function event(int $id): ResponseInterface
    {
        $body = $this->request->getJSON(true) ?? [];
        $this->service->recordEvent($id, (string) ($body['type'] ?? ''));

        return $this->respondSuccess(null, 'سُجّل الحدث');
    }
}
