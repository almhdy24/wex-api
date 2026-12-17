<?php

declare(strict_types=1);

namespace App\Validation\Order;

use App\Libraries\KhartoumDay;
use App\Validation\Catalog\CatalogRequest;
use Config\Wex;

/**
 * GET /admin/orders query. Cursor mode is selected by `cursor` or `limit` (cap 50); otherwise page/per_page apply.
 * Filters: status, delivery_type, q (order number, phone or customer name), date_from/date_to (Khartoum days,
 * converted to a UTC window), lock_before (UTC ISO time), sla_hours (1..720), has_coupon (1|0).
 */
final class AdminOrderListRequest extends CatalogRequest
{
    protected function rules(array $query): array
    {
        $out = [];
        $status = $this->scalar($query, 'status');
        if ($status !== null) {
            in_array($status, Wex::ORDER_STATUSES, true) ? $out['status'] = $status : $this->errors['status'] = lang('AdminList.status_invalid');
        }
        $delivery = $this->scalar($query, 'delivery_type');
        if ($delivery !== null) {
            in_array($delivery, Wex::DELIVERY_TYPES, true) ? $out['delivery_type'] = $delivery : $this->errors['delivery_type'] = lang('AdminList.status_invalid');
        }
        $q = $this->scalar($query, 'q');
        if ($q !== null) {
            mb_strlen($q) > 60 ? $this->errors['q'] = lang('AdminList.q_long') : $out['q'] = $q;
        }

        $from = $this->scalar($query, 'date_from');
        $to   = $this->scalar($query, 'date_to');
        if ($from !== null) {
            ($s = KhartoumDay::startUtc($from)) === null ? $this->errors['date_from'] = lang('AdminList.date_invalid') : $out['created_from_utc'] = $s;
        }
        if ($to !== null) {
            ($e = KhartoumDay::endExclusiveUtc($to)) === null ? $this->errors['date_to'] = lang('AdminList.date_invalid') : $out['created_before_utc'] = $e;
        }
        if (isset($out['created_from_utc'], $out['created_before_utc']) && $out['created_from_utc'] >= $out['created_before_utc']) {
            $this->errors['date_to'] = lang('AdminList.date_order');
        }

        $lock = $this->scalar($query, 'lock_before');
        if ($lock !== null) {
            $ts = strtotime($lock);
            $ts === false || preg_match('/\A\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $lock) !== 1
                ? $this->errors['lock_before'] = lang('AdminList.datetime_invalid')
                : $out['lock_before_utc'] = gmdate('Y-m-d H:i:s', $ts);
        }

        $sla = $this->scalar($query, 'sla_hours');
        if ($sla !== null) {
            $n = filter_var($sla, FILTER_VALIDATE_INT);
            $n === false || $n < 1 || $n > 720 ? $this->errors['sla_hours'] = lang('AdminList.sla_range') : $out['sla_hours'] = $n;
        }

        $coupon = $this->scalar($query, 'has_coupon');
        if ($coupon !== null) {
            if (in_array($coupon, ['1', 'true'], true)) {
                $out['has_coupon'] = true;
            } elseif (in_array($coupon, ['0', 'false'], true)) {
                $out['has_coupon'] = false;
            } else {
                $this->errors['has_coupon'] = lang('AdminList.flag_invalid');
            }
        }

        $cursor = $this->scalar($query, 'cursor');
        if ($cursor !== null && strlen($cursor) > 300) {
            $this->errors['cursor'] = lang('AdminList.cursor_invalid');
        }
        $out['cursor'] = $cursor;
        $out['limit']  = null;
        $limit = $query['limit'] ?? null;
        if ($limit !== null && $limit !== '') {
            $n = filter_var($limit, FILTER_VALIDATE_INT);
            $n === false || $n < 1 || $n > 50 ? $this->errors['limit'] = lang('AdminList.limit_range') : $out['limit'] = $n;
        }
        $out['cursor_mode'] = $cursor !== null || $out['limit'] !== null;

        $sort = $this->scalar($query, 'sort');
        if ($sort === 'oldest' && !$out['cursor_mode']) {
            $out['sort'] = 'oldest';
        } elseif ($sort !== null && $sort !== 'newest') {
            $this->errors['sort'] = lang('AdminList.type_invalid');
        }

        return $out;
    }
}
