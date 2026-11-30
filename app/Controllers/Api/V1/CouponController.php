<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1;

use App\Exceptions\ValidationFailedException;
use App\Services\CartQuoteService;
use App\Validation\Store\CouponValidateRequest;
use CodeIgniter\HTTP\ResponseInterface;

/** Server-authoritative coupon check for the signed-in customer (includes the per-user limit). */
class CouponController extends BaseApiController
{
    /** POST /api/v1/coupons/validate */
    public function check(): ResponseInterface
    {
        $v = CouponValidateRequest::validated($this->getJsonBody());
        $q = (new CartQuoteService())->quote($v['items'], $v['order_type'], $v['shipping_zone_id'], $v['code'], (int) $this->currentUser()->id);
        if (!$q['coupon']['valid']) {
            throw new ValidationFailedException(['coupon_code' => (string) $q['coupon']['message']]);
        }

        return $this->respondSuccess($q, lang('Store.coupon_validated'))->setHeader('Cache-Control', 'private, no-store');
    }
}
