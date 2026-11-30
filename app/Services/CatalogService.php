<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\NotFoundException;
use App\Libraries\ArabicSearch;
use App\Models\BrandModel;
use App\Models\ProductModel;
use App\Presenters\PublicProductPresenter;

/**
 * Catalog reads beyond the plain list: facets, search suggestions, related products and compare.
 * Public data only: prices are SDG, private spec fields are never indexed or shown.
 */
class CatalogService
{
    public const RELATED_MAX = 12;
    private const SUGGEST_TTL = 60;

    public function __construct(
        private ?ProductService $products = null,
        private ?SpecSchemaService $specs = null,
        private ?ProductModel $productModel = null,
    ) {
        $this->products     ??= new ProductService();
        $this->specs        ??= new SpecSchemaService();
        $this->productModel ??= new ProductModel();
    }

    // ------------------------------------------------------------------ facets

    /**
     * Filter facets for the current selection. Each field is counted over the products matching every
     * OTHER active filter (so selecting 16GB still shows the 8GB count). Cost: one COUNT, one grouped
     * query for all untouched fields, plus one grouped query per field that has a selection.
     *
     * @return array{total:int,facets:list<array<string,mixed>>}
     */
    public function facets(array $filters): array
    {
        $cat = isset($filters['category']) && !ctype_digit((string) $filters['category']) ? (string) $filters['category'] : null;
        if ($cat === null && isset($filters['category'])) {
            $c = (new \App\Models\CategoryModel())->find((int) $filters['category']);
            $cat = $c ? (string) $c->slug : null;
        }
        $type = isset($filters['type']) && !in_array($filters['type'], \Config\Wex::PRODUCT_TYPES, true) ? (string) $filters['type'] : null;
        $fields = $this->specs->filterableFields($cat, $type);
        $selected = (array) ($filters['spec'] ?? []);

        $total = $this->base($filters)->countAllResults();

        $untouched = [];
        $rowsByField = [];
        foreach ($fields as $f) {
            if (!isset($selected[$f['key']])) {
                $untouched[] = $f['key'];
            }
        }
        if ($untouched !== []) {
            foreach ($this->counts($filters, null, $untouched) as $r) {
                $rowsByField[$r['field_key']][] = $r;
            }
        }
        foreach ($fields as $f) {
            if (isset($selected[$f['key']])) {
                foreach ($this->counts($filters, $f['key'], [$f['key']]) as $r) {
                    $rowsByField[$r['field_key']][] = $r;
                }
            }
        }

        $out = [];
        foreach ($fields as $f) {
            $facet = $this->shape($f, $rowsByField[$f['key']] ?? [], $selected[$f['key']] ?? null);
            if ($facet !== null) {
                $out[] = $facet;
            }
        }

        return ['total' => $total, 'facets' => $out];
    }

    /** products builder with the visibility rules and all filters (minus $except spec field). */
    private function base(array $filters, ?string $except = null)
    {
        $b = \Config\Database::connect()->table('products')->where('products.is_active', 1)->where('products.deleted_at', null);
        $this->products->applyCatalogFilters($b, $filters, $except);

        return $b;
    }

    /** @return list<array{field_key:string,value:string,num:?string,c:int|string}> */
    private function counts(array $filters, ?string $except, array $keys): array
    {
        $b = $this->base($filters, $except);

        return $b->select('spec_index.field_key, spec_index.value, spec_index.num, COUNT(DISTINCT spec_index.product_id) AS c', false)
            ->join('spec_index', 'spec_index.product_id = products.id')
            ->whereIn('spec_index.field_key', $keys)
            ->groupBy('spec_index.field_key, spec_index.value, spec_index.num')
            ->limit(2000)
            ->get()->getResultArray();
    }

    private function shape(array $f, array $rows, mixed $sel): ?array
    {
        $base = ['key' => $f['key'], 'label' => $f['label'], 'type' => $f['type'], 'unit' => $f['unit'], 'group' => $f['group']];
        $count = [];
        foreach ($rows as $r) {
            $count[(string) $r['value']] = (int) $r['c'];
        }
        switch ($f['type']) {
            case 'select':
            case 'multiselect':
                $selVals = $sel['values'] ?? [];
                $opts = [];
                $seen = [];
                foreach ($f['options'] as $o) {
                    if (!$o['is_active']) {
                        continue;
                    }
                    $seen[$o['value']] = true;
                    $c = $count[$o['value']] ?? 0;
                    if ($c > 0 || in_array($o['value'], $selVals, true)) {
                        $opts[] = ['value' => $o['value'], 'label' => $o['label'], 'count' => $c, 'selected' => in_array($o['value'], $selVals, true)];
                    }
                }
                foreach ($count as $v => $c) {
                    if (!isset($seen[(string) $v]) && $v !== \App\Libraries\SpecValidator::OTHER) {
                        $opts[] = ['value' => (string) $v, 'label' => (string) $v, 'count' => $c, 'selected' => in_array((string) $v, $selVals, true)];
                    }
                }
                return $opts === [] ? null : $base + ['options' => $opts];
            case 'boolean':
                $selVals = $sel['values'] ?? [];
                $opts = [];
                foreach (['1' => 'Catalog.yes', '0' => 'Catalog.no'] as $v => $key) {
                    if (($count[$v] ?? 0) > 0 || in_array($v, $selVals, true)) {
                        $opts[] = ['value' => $v, 'label' => lang($key), 'count' => $count[$v] ?? 0, 'selected' => in_array($v, $selVals, true)];
                    }
                }
                return $opts === [] ? null : $base + ['options' => $opts];
            case 'number':
            case 'range':
                $nums = [];
                foreach ($rows as $r) {
                    if ($r['num'] !== null) {
                        $nums[] = [(float) $r['num'], (int) $r['c']];
                    }
                }
                if ($nums === []) {
                    return null;
                }
                sort($nums);
                $min = $nums[0][0];
                $max = end($nums)[0];

                return $base + [
                    'range'    => ['min' => $min + 0, 'max' => $max + 0, 'buckets' => self::buckets($nums, $min, $max)],
                    'selected' => $sel !== null ? ['min' => $sel['min'] ?? null, 'max' => $sel['max'] ?? null] : null,
                ];
            default:
                return null;
        }
    }

    /** At most 5 buckets; few distinct values get one bucket each. @param list<array{0:float,1:int}> $nums */
    private static function buckets(array $nums, float $min, float $max): array
    {
        if (count($nums) <= 5 || $max <= $min) {
            return array_map(static fn ($n) => ['min' => $n[0] + 0, 'max' => $n[0] + 0, 'count' => $n[1]], $nums);
        }
        $step = ($max - $min) / 5;
        $out = [];
        for ($i = 0; $i < 5; $i++) {
            $lo = $min + $step * $i;
            $hi = $i === 4 ? $max : $min + $step * ($i + 1);
            $c = 0;
            foreach ($nums as [$v, $n]) {
                if ($v >= $lo && ($i === 4 ? $v <= $hi : $v < $hi)) {
                    $c += $n;
                }
            }
            $out[] = ['min' => round($lo, 2) + 0, 'max' => round($hi, 2) + 0, 'count' => $c];
        }

        return $out;
    }

    // ------------------------------------------------------------------ suggestions

    /** @return array{products:list<array>,brands:list<array>} */
    public function suggestions(string $q): array
    {
        $norm = ArabicSearch::normalize($q);
        $key = 'sugg_' . md5($norm);
        try {
            $hit = cache($key);
        } catch (\Throwable) {
            $hit = null;
        }
        if (is_array($hit)) {
            return $hit;
        }

        $b = $this->productModel->select('products.id, products.slug, products.name, products.type')->where('products.is_active', 1);
        $tokens = ArabicSearch::tokens($norm);
        foreach ($tokens as $tok) {
            $b->like('products.search_text', ' ' . $tok);
        }
        $products = $tokens === [] ? [] : array_map(
            static fn ($p) => ['id' => (int) $p->id, 'slug' => (string) $p->slug, 'name' => (string) $p->name, 'type' => (string) $p->type],
            $b->orderBy('products.is_featured', 'DESC')->orderBy('products.id', 'DESC')->findAll(6),
        );
        $brands = [];
        if ($tokens !== []) {
            $bm = new BrandModel();
            foreach ($tokens as $tok) {
                $bm->like('name', $tok);
            }
            foreach ($bm->findAll(4) as $br) {
                $brands[] = ['id' => (int) $br->id, 'name' => (string) $br->name, 'slug' => (string) $br->slug];
            }
        }
        $out = ['products' => $products, 'brands' => $brands];
        try {
            cache()->save($key, $out, self::SUGGEST_TTL);
        } catch (\Throwable) {
        }

        return $out;
    }

    // ------------------------------------------------------------------ related

    /** Same type (and product type) first, same brand, nearest price. One product query + the list's image query. */
    public function related(string $slug, int $limit = 8): array
    {
        $p = $this->productModel->where('is_active', 1)->groupStart()->where('slug', $slug)->orWhere('id', ctype_digit($slug) ? (int) $slug : 0)->groupEnd()->first();
        if (!$p) {
            throw new NotFoundException(lang('Api.product_not_found'));
        }
        $limit = max(1, min(self::RELATED_MAX, $limit));
        // ints only (cast): safe to inline into the ordering expressions
        $brand = (int) $p->brand_id;
        $price = (int) $p->price_aed;
        $sub = $p->subcategory ?? null;
        $b = $this->productModel->where('is_active', 1)->where('id !=', (int) $p->id)->where('category_id', (int) $p->category_id);
        if ($sub !== null && $sub !== '') {
            $b->orderBy('CASE WHEN subcategory = ' . $this->productModel->db->escape($sub) . ' THEN 0 ELSE 1 END', 'ASC', false);
        }
        $rows = $b->orderBy('CASE WHEN brand_id = ' . $brand . ' THEN 0 ELSE 1 END', 'ASC', false)
            ->orderBy('ABS(price_aed - ' . $price . ')', 'ASC', false)
            ->orderBy('id', 'DESC')
            ->findAll($limit);

        return PublicProductPresenter::presentCollection($this->products->formatList($rows));
    }

    // ------------------------------------------------------------------ compare

    /**
     * Spec rows aligned across 2-3 products by the schema (label, group, order), with a flag for rows
     * whose values differ. Public fields only.
     *
     * @param list<int> $ids
     */
    public function compare(array $ids): array
    {
        $found = [];
        foreach ($this->productModel->where('is_active', 1)->whereIn('id', $ids)->findAll() as $p) {
            $found[(int) $p->id] = $p;
        }
        if (count($found) !== count($ids)) {
            throw new NotFoundException(lang('Catalog.q_ids_missing'));
        }
        $ordered = array_map(static fn ($id) => $found[$id], $ids);
        $items = PublicProductPresenter::presentCollection($this->products->formatList($ordered));

        $brandIds = array_values(array_unique(array_filter(array_map(static fn ($p) => (int) $p->brand_id, $ordered))));
        $brands = [];
        if ($brandIds !== []) {
            foreach ((new BrandModel())->whereIn('id', $brandIds)->findAll() as $br) {
                $brands[(int) $br->id] = (string) $br->name;
            }
        }
        foreach ($items as $i => $it) {
            $items[$i]['brand'] = $brands[(int) $ordered[$i]->brand_id] ?? null;
            unset($items[$i]['specs']); // the aligned rows below replace the per-product map
        }

        $cells = array_map(fn ($p) => $this->specs->comparable((string) $p->type, $p->getSpecData(), $p->subcategory ?? null), $ordered);
        $rows = [];
        foreach ($cells as $cell) {
            foreach ($cell as $key => $c) {
                $rows[$key] ??= ['key' => $key, 'label' => $c['label'], 'group' => $c['group'], 'unit' => $c['unit'], 'order' => $c['order']];
            }
        }
        uasort($rows, static fn ($a, $b) => [$a['order'], $a['label']] <=> [$b['order'], $b['label']]);
        $out = [];
        foreach ($rows as $key => $r) {
            $values = [];
            $raws = [];
            foreach ($cells as $cell) {
                $values[] = $cell[$key]['display'] ?? null;
                $raws[] = $cell[$key]['raw'] ?? null;
            }
            unset($r['order']);
            $out[] = $r + ['values' => $values, 'different' => count(array_unique(array_map(static fn ($x) => $x ?? "\0", $raws))) > 1];
        }

        return ['products' => $items, 'rows' => $out];
    }
}
