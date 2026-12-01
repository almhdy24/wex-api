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

        $optionKeys = [];
        $numeric = [];
        foreach ($fields as $f) {
            if (in_array($f['type'], ['number', 'range'], true)) {
                $numeric[$f['key']] = $this->numericFacet($filters, isset($selected[$f['key']]) ? $f['key'] : null, $f['key']);
            } elseif (!isset($selected[$f['key']])) {
                $optionKeys[] = $f['key'];
            }
        }
        $rowsByField = [];
        if ($optionKeys !== []) {
            foreach ($this->counts($filters, null, $optionKeys) as $r) {
                $rowsByField[$r['field_key']][] = $r;
            }
        }
        foreach ($fields as $f) {
            if (isset($selected[$f['key']]) && !isset($numeric[$f['key']])) {
                foreach ($this->counts($filters, $f['key'], [$f['key']]) as $r) {
                    $rowsByField[$r['field_key']][] = $r;
                }
            }
        }

        $out = [];
        foreach ($fields as $f) {
            $facet = isset($numeric[$f['key']])
                ? $this->shapeNumeric($f, $numeric[$f['key']], $selected[$f['key']] ?? null)
                : $this->shape($f, $rowsByField[$f['key']] ?? [], $selected[$f['key']] ?? null);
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

    /**
     * Option counts for select/multiselect/boolean fields (one row per value, bounded by the option list;
     * (product_id, field_key, value) is unique so COUNT(*) is a product count).
     *
     * @return list<array{field_key:string,value:string,c:int|string}>
     */
    private function counts(array $filters, ?string $except, array $keys): array
    {
        $b = $this->base($filters, $except);

        return $b->select('spec_index.field_key, spec_index.value, COUNT(*) AS c', false)
            ->join('spec_index', 'spec_index.product_id = products.id')
            ->whereIn('spec_index.field_key', $keys)
            ->groupBy('spec_index.field_key, spec_index.value')
            ->orderBy('spec_index.field_key, spec_index.value')
            ->limit(3000)
            ->get()->getResultArray();
    }

    /**
     * Number/range facet computed entirely in SQL: MIN/MAX/COUNT(DISTINCT) first, then either one row per
     * value (<= 5 distinct values) or five conditional bucket sums. Never reads per-value rows.
     *
     * @return array{min:float,max:float,buckets:list<array{min:float|int,max:float|int,count:int}>}|null
     */
    private function numericFacet(array $filters, ?string $except, string $key): ?array
    {
        $join = fn () => $this->base($filters, $except)->join('spec_index', 'spec_index.product_id = products.id')
            ->where('spec_index.field_key', $key)->where('spec_index.num IS NOT NULL', null, false);
        $st = $join()->select('MIN(spec_index.num) AS lo, MAX(spec_index.num) AS hi, COUNT(DISTINCT spec_index.num) AS d', false)->get()->getRowArray();
        if (!$st || $st['lo'] === null) {
            return null;
        }
        $lo = (float) $st['lo'];
        $hi = (float) $st['hi'];
        if ((int) $st['d'] <= 5 || $hi <= $lo) {
            $rows = $join()->select('spec_index.num AS n, COUNT(*) AS c', false)->groupBy('spec_index.num')->orderBy('spec_index.num')->limit(5)->get()->getResultArray();
            $buckets = array_map(static fn ($r) => ['min' => (float) $r['n'] + 0, 'max' => (float) $r['n'] + 0, 'count' => (int) $r['c']], $rows);
        } else {
            $step = ($hi - $lo) / 5;
            $sel = [];
            for ($i = 0; $i < 5; $i++) {
                $a = sprintf('%.6F', $lo + $step * $i);
                $bnd = sprintf('%.6F', $lo + $step * ($i + 1));
                $cond = $i === 4 ? "spec_index.num >= {$a}" : "spec_index.num >= {$a} AND spec_index.num < {$bnd}";
                $sel[] = "SUM(CASE WHEN {$cond} THEN 1 ELSE 0 END) AS b{$i}";
            }
            $r = $join()->select(implode(', ', $sel), false)->get()->getRowArray();
            $buckets = [];
            for ($i = 0; $i < 5; $i++) {
                $buckets[] = ['min' => round($lo + $step * $i, 2) + 0, 'max' => round($i === 4 ? $hi : $lo + $step * ($i + 1), 2) + 0, 'count' => (int) $r["b{$i}"]];
            }
        }

        return ['min' => $lo, 'max' => $hi, 'buckets' => $buckets];
    }

    private function shapeNumeric(array $f, ?array $n, mixed $sel): ?array
    {
        if ($n === null) {
            return null;
        }

        return ['key' => $f['key'], 'label' => $f['label'], 'type' => $f['type'], 'unit' => $f['unit'], 'group' => $f['group'],
            'range' => ['min' => $n['min'] + 0, 'max' => $n['max'] + 0, 'buckets' => $n['buckets']],
            'selected' => $sel !== null ? ['min' => $sel['min'] ?? null, 'max' => $sel['max'] ?? null] : null];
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
            default:
                return null;
        }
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

        $tokens = ArabicSearch::tokens($norm);
        $products = [];
        $brands = [];
        if ($tokens !== []) {
            $b = $this->productModel->select('products.id, products.slug, products.name, products.type')->where('products.is_active', 1);
            // same matching as the list search, including the name fallback for rows whose index is cleared
            $this->products->applySearch($b, $norm);
            $products = array_map(
                static fn ($p) => ['id' => (int) $p->id, 'slug' => (string) $p->slug, 'name' => (string) $p->name, 'type' => (string) $p->type],
                $b->orderBy('products.is_featured', 'DESC')->orderBy('products.id', 'DESC')->findAll(6),
            );
            // brands: active only, matched on the normalised name and its cross-script spellings (the table is tiny)
            foreach ((new BrandModel())->where('is_active', 1)->orderBy('name', 'ASC')->findAll(500) as $br) {
                $hay = ArabicSearch::index((string) $br->name);
                $ok = true;
                foreach ($tokens as $tok) {
                    $ok = $ok && str_contains($hay, ' ' . $tok);
                }
                if ($ok) {
                    $brands[] = ['id' => (int) $br->id, 'name' => (string) $br->name, 'slug' => (string) $br->slug];
                    if (count($brands) >= 4) {
                        break;
                    }
                }
            }
        }
        $out = ['products' => $products, 'brands' => $brands];
        if ($products !== [] || $brands !== []) { // empty results are not cached: one file per random query would never be collected
            try {
                cache()->save($key, $out, self::SUGGEST_TTL);
            } catch (\Throwable) {
            }
        }

        return $out;
    }

    /** Deletes suggestion cache files older than $maxAgeSeconds (the file cache handler never collects expired entries). */
    public static function purgeSuggestionCache(int $maxAgeSeconds = 3600): int
    {
        $dir = rtrim((string) (config('Cache')->storePath ?? WRITEPATH . 'cache'), '/');
        $n = 0;
        foreach (glob($dir . '/*sugg_*') ?: [] as $f) {
            if (is_file($f) && filemtime($f) < time() - $maxAgeSeconds && @unlink($f)) {
                $n++;
            }
        }

        return $n;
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
            // distance without a negative intermediate: price_aed is UNSIGNED and MySQL rejects `price_aed - N` below zero
            ->orderBy('CASE WHEN price_aed > ' . $price . ' THEN price_aed - ' . $price . ' ELSE ' . $price . ' - price_aed END', 'ASC', false)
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
        // Deleted, inactive or draft ids are dropped silently (the request order of the rest is kept): the client
        // compares what is still on sale instead of failing the whole table.
        $ordered = array_values(array_map(static fn ($id) => $found[$id], array_values(array_filter($ids, static fn ($id) => isset($found[$id])))));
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
                $raws[] = $cell[$key]['display'] ?? null; // display text: two different custom ("other") values must differ
            }
            unset($r['order']);
            $out[] = $r + ['values' => $values, 'different' => count(array_unique(array_map(static fn ($x) => $x ?? "\0", $raws))) > 1];
        }

        return ['products' => $items, 'rows' => $out];
    }
}
