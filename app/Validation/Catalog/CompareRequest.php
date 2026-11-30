<?php

declare(strict_types=1);

namespace App\Validation\Catalog;

/** GET /products/compare?ids=1,2,3 : two or three distinct product ids. */
final class CompareRequest extends CatalogRequest
{
    protected function rules(array $query): array
    {
        $raw = $query['ids'] ?? null;
        $parts = is_array($raw) ? $raw : explode(',', is_string($raw) ? $raw : '');
        $ids = [];
        foreach ($parts as $p) {
            $p = is_scalar($p) ? trim((string) $p) : '';
            if ($p === '') {
                continue;
            }
            if (!ctype_digit($p) || (int) $p < 1) {
                $this->errors['ids'] = lang('Catalog.q_ids');
                return ['ids' => []];
            }
            $ids[(int) $p] = (int) $p;
        }
        $ids = array_values($ids);
        if (count($ids) < 2 || count($ids) > 3) {
            $this->errors['ids'] = lang('Catalog.q_ids');
        }
        return ['ids' => $ids];
    }
}
