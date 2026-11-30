<?php

declare(strict_types=1);

namespace App\Validation\Admin;

use App\Enums\ExportEntity;
use App\Validation\Store\StoreRequest;

/**
 * POST /admin/exports/log {entity: orders|products, row_count: 0..100000, filters?: {...}}.
 * `filters` keeps only allowlisted, short, token-like values (status, dates, flags). Free text (search, names,
 * phones) is never stored: a `q` filter is recorded as {"search": true} only.
 */
final class ExportLogRequest extends StoreRequest
{
    private const FILTER_KEYS = ['status', 'delivery_type', 'date_from', 'date_to', 'has_coupon', 'sla_hours', 'type', 'category', 'brand', 'is_active', 'stock'];

    protected function rules(array $body, bool $partial): array
    {
        $entity = is_string($body['entity'] ?? null) ? ExportEntity::tryFrom($body['entity']) : null;
        if ($entity === null) {
            $this->errors['entity'] = lang('AdminList.export_entity_invalid');
        }

        $n = $body['row_count'] ?? null;
        $count = is_int($n) ? $n : (is_string($n) ? filter_var($n, FILTER_VALIDATE_INT) : false);
        if ($count === false || $count < 0 || $count > 100000) {
            $this->errors['row_count'] = lang('AdminList.export_rows_invalid');
            $count = 0;
        }

        $summary = [];
        $filters = $body['filters'] ?? [];
        if (!is_array($filters)) {
            $this->errors['filters'] = lang('AdminList.export_filters_invalid');
            $filters = [];
        }
        foreach ($filters as $k => $v) {
            if ($k === 'q') {
                if (is_string($v) && trim($v) !== '') {
                    $summary['search'] = true;
                }
                continue;
            }
            if (!in_array($k, self::FILTER_KEYS, true) || $v === null || $v === '') {
                continue;
            }
            if (is_bool($v)) {
                $summary[$k] = $v;
            } elseif ((is_string($v) || is_int($v)) && preg_match('/\A[A-Za-z0-9_.:\-]{1,40}\z/', (string) $v) === 1) {
                $summary[$k] = is_int($v) ? $v : (string) $v;
            } else {
                $this->errors['filters'] = lang('AdminList.export_filters_invalid');
            }
        }

        return ['entity' => $entity, 'row_count' => (int) $count, 'filters' => $summary];
    }
}
