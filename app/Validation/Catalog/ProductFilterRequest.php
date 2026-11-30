<?php

declare(strict_types=1);

namespace App\Validation\Catalog;

use App\Services\SpecSchemaService;

/**
 * Filters shared by GET /products and GET /products/facets: the whitelisted base filters plus
 * spec[key]=v, spec[key][]=v&spec[key][]=w (OR inside a field, AND across fields) and
 * spec[key][min]=&spec[key][max]= for number/range fields. Keys must be filterable public schema fields.
 */
class ProductFilterRequest extends CatalogRequest
{
    public const BASE_KEYS = [
        'type', 'category', 'brand', 'condition', 'min_price_sdg', 'max_price_sdg',
        'featured', 'in_stock', 'deal', 'q',
    ];
    public const MAX_SPEC_FILTERS = 8;
    public const MAX_VALUES = 20;

    protected function rules(array $query): array
    {
        $out = [];
        foreach (self::BASE_KEYS as $k) {
            $v = $query[$k] ?? null;
            if (is_string($v) && trim($v) !== '') {
                $out[$k] = trim($v);
            }
        }
        // `search` is what the web header sends; accept it as an alias of q
        if (!isset($out['q']) && is_string($query['search'] ?? null) && trim($query['search']) !== '') {
            $out['q'] = trim($query['search']);
        }
        if (isset($out['type']) && $out['type'] === 'all') {
            unset($out['type']);
        }
        if (isset($out['type']) && !$this->knownType($out['type'])) {
            $this->errors['type'] = lang('Catalog.q_type_unknown');
            unset($out['type']);
        }
        $spec = $query['spec'] ?? null;
        if ($spec !== null && !is_array($spec)) {
            $this->errors['spec'] = lang('Catalog.q_spec_value');
            return $out;
        }
        if (is_array($spec) && $spec !== []) {
            $out['spec'] = $this->specFilters($spec, $out);
        }
        return $out;
    }

    private function knownType(string $type): bool
    {
        if (in_array($type, \Config\Wex::PRODUCT_TYPES, true)) {
            return true;
        }

        return in_array(SpecSchemaService::resolveSubtype($type), (new SpecSchemaService())->subtypeValues(), true);
    }

    /** @return array<string,array{values?:list<string>,min?:?float,max?:?float}> */
    private function specFilters(array $spec, array $base): array
    {
        if (count($spec) > self::MAX_SPEC_FILTERS) {
            $this->errors['spec'] = lang('Catalog.q_spec_too_many');
            return [];
        }
        $svc = new SpecSchemaService();
        $typeKey = isset($base['type']) && !in_array($base['type'], \Config\Wex::PRODUCT_TYPES, true) ? $base['type'] : null;
        $cat = $base['category'] ?? null;
        if (is_string($cat) && ctype_digit($cat)) {
            // a numeric category id is resolved so the category-scoped schema still validates spec[]
            $row = (new \App\Models\CategoryModel())->find((int) $cat);
            $cat = $row ? (string) $row->slug : null;
        }
        $cat = is_string($cat) ? $cat : null;
        $fields = [];
        foreach ($svc->filterableFields($cat, $typeKey) as $f) {
            $fields[$f['key']] = $f;
        }
        $out = [];
        foreach ($spec as $key => $raw) {
            $name = 'spec[' . (is_string($key) ? $key : (string) $key) . ']';
            if (!is_string($key) || !isset($fields[$key])) {
                $this->errors[$name] = lang('Catalog.q_spec_unknown');
                continue;
            }
            $type = $fields[$key]['type'];
            if (in_array($type, ['number', 'range'], true)) {
                $r = $this->numeric($raw);
                if ($r === null) {
                    $this->errors[$name] = lang('Catalog.q_spec_value');
                    continue;
                }
                $out[$key] = $r;
                continue;
            }
            $vals = is_array($raw) ? array_values($raw) : explode(',', (string) $raw);
            $vals = array_values(array_unique(array_filter(array_map(static fn ($v) => is_scalar($v) ? trim((string) $v) : '', $vals), static fn ($v) => $v !== '')));
            if ($vals === [] || count($vals) > self::MAX_VALUES || array_filter($vals, static fn ($v) => mb_strlen($v) > 120)) {
                $this->errors[$name] = lang('Catalog.q_spec_value');
                continue;
            }
            if ($type === 'boolean') {
                $vals = array_map(static fn ($v) => in_array(strtolower($v), ['1', 'true', 'yes'], true) ? '1' : (in_array(strtolower($v), ['0', 'false', 'no'], true) ? '0' : $v), $vals);
                if (array_diff($vals, ['0', '1'])) {
                    $this->errors[$name] = lang('Catalog.q_spec_value');
                    continue;
                }
            }
            $out[$key] = ['values' => $vals];
        }
        return $out;
    }

    /** @return array{min:?float,max:?float}|null */
    private function numeric(mixed $raw): ?array
    {
        if (is_array($raw)) {
            $min = $raw['min'] ?? null;
            $max = $raw['max'] ?? null;
        } elseif (is_string($raw) && str_contains($raw, '-') && !str_starts_with($raw, '-')) {
            [$min, $max] = array_pad(explode('-', $raw, 2), 2, null);
        } else {
            $min = $max = $raw;
        }
        foreach ([&$min, &$max] as &$v) {
            if ($v === null || $v === '') {
                $v = null;
            } elseif (is_numeric($v)) {
                $v = (float) $v;
            } else {
                return null;
            }
        }
        unset($v);
        if ($min === null && $max === null || ($min !== null && $max !== null && $min > $max)) {
            return null;
        }
        return ['min' => $min, 'max' => $max];
    }
}
