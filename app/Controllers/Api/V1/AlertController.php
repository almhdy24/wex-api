<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1;

use App\Services\AlertService;
use App\Validation\Store\AlertCreateRequest;
use CodeIgniter\HTTP\ResponseInterface;

/** Customer product alerts (back in stock / price drop). */
class AlertController extends BaseApiController
{
    protected AlertService $alerts;

    public function __construct(?AlertService $alerts = null)
    {
        $this->alerts = $alerts ?? new AlertService();
    }

    /** GET /api/v1/alerts */
    public function index(): ResponseInterface
    {
        return $this->respondSuccess($this->alerts->list((int) $this->currentUser()->id), lang('Store.alerts_list'))
            ->setHeader('Cache-Control', 'private, no-store');
    }

    /** POST /api/v1/alerts */
    public function create(): ResponseInterface
    {
        $v = AlertCreateRequest::validated($this->getJsonBody());
        $a = $this->alerts->create((int) $this->currentUser()->id, (int) $v['product_id'], $v['type'], $v['target_price']);

        return $this->respondSuccess($a, lang('Store.alert_created'), 201);
    }

    /** DELETE /api/v1/alerts/{id} */
    public function delete(string $id): ResponseInterface
    {
        $this->alerts->delete((int) $this->currentUser()->id, ctype_digit($id) ? (int) $id : 0);

        return $this->respondSuccess(null, lang('Store.alert_deleted'));
    }
}
