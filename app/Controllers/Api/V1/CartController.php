<?php

namespace App\Controllers\Api\V1;

use App\Services\CartQuoteService;
use CodeIgniter\HTTP\ResponseInterface;

class CartController extends BaseApiController
{
    /** POST /api/v1/cart/quote {items:[{product_id,quantity}], delivery_type?, shipping_zone_id?} */
    public function quote(): ResponseInterface
    {
        $b = $this->request->getJSON(true) ?? [];
        $q = (new CartQuoteService())->quote(
            (array) ($b['items'] ?? []),
            (string) ($b['delivery_type'] ?? 'pickup'),
            isset($b['shipping_zone_id']) ? (int) $b['shipping_zone_id'] : null
        );

        return $this->respondSuccess($q, 'ملخص السلة');
    }
}
