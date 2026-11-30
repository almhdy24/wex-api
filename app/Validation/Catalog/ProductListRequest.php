<?php

declare(strict_types=1);

namespace App\Validation\Catalog;

/**
 * GET /products: filters + sort + paging. Cursor mode is selected by `cursor` or `limit`
 * (cap 50); otherwise the legacy page/per_page mode applies unchanged.
 */
final class ProductListRequest extends ProductFilterRequest
{
    public const SORTS = ['newest', 'price_asc', 'price_desc', 'featured'];

    protected function rules(array $query): array
    {
        $out = parent::rules($query);
        $sort = $this->scalar($query, 'sort');
        $out['sort'] = $sort !== null && in_array($sort, self::SORTS, true) ? $sort : 'newest';
        $cursor = $this->scalar($query, 'cursor');
        if ($cursor !== null && strlen($cursor) > 300) {
            $this->errors['cursor'] = lang('Catalog.q_bad_cursor');
        }
        $out['cursor'] = $cursor;
        $limit = $query['limit'] ?? null;
        $out['limit']  = null;
        if ($limit !== null && $limit !== '') {
            $n = filter_var($limit, FILTER_VALIDATE_INT);
            $out['limit'] = $n === false ? null : max(1, min(50, $n));
        }
        $out['cursor_mode'] = $cursor !== null || $limit !== null && $limit !== '';
        return $out;
    }
}
