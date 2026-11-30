<?php

declare(strict_types=1);

namespace App\Validation\Catalog;

use App\Enums\AlertType;

/**
 * Query of GET /admin/alerts and GET /admin/customers: limit (1..50, default 20), cursor, q (<= 60 chars),
 * type (alerts only: back_in_stock|price_drop), is_active (customers only: 1|0).
 */
final class AdminCursorListRequest extends CatalogRequest
{
    protected function rules(array $query): array
    {
        $out = ['limit' => 20, 'cursor' => null];
        $limit = $query['limit'] ?? null;
        if ($limit !== null && $limit !== '') {
            $n = filter_var($limit, FILTER_VALIDATE_INT);
            $n === false || $n < 1 || $n > 50 ? $this->errors['limit'] = lang('AdminList.limit_range') : $out['limit'] = $n;
        }
        $cursor = $this->scalar($query, 'cursor');
        if ($cursor !== null) {
            strlen($cursor) > 300 ? $this->errors['cursor'] = lang('AdminList.cursor_invalid') : $out['cursor'] = $cursor;
        }
        $q = $this->scalar($query, 'q');
        if ($q !== null) {
            mb_strlen($q) > 60 ? $this->errors['q'] = lang('AdminList.q_long') : $out['q'] = $q;
        }
        $type = $this->scalar($query, 'type');
        if ($type !== null) {
            AlertType::tryFrom($type) === null ? $this->errors['type'] = lang('AdminList.type_invalid') : $out['type'] = $type;
        }
        $active = $this->scalar($query, 'is_active');
        if ($active !== null) {
            in_array($active, ['0', '1'], true) ? $out['is_active'] = (int) $active : $this->errors['is_active'] = lang('AdminList.flag_invalid');
        }

        return $out;
    }
}
