<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\ArabicSearch;
use App\Models\BrandModel;
use App\Models\CategoryModel;
use App\Models\ProductModel;
use App\Models\SpecIndexModel;

/**
 * Maintains the derived catalog indexes of products: search_text (Arabic-normalised title, brand,
 * model, searchable public specs) and spec_index (filterable public spec values).
 * Batched: a fixed number of queries per chunk, never per-product lookups.
 */
class CatalogIndexService
{
    public function __construct(
        private ?ProductModel $products = null,
        private ?SpecIndexModel $index = null,
        private ?SpecSchemaService $specs = null,
    ) {
        $this->products ??= new ProductModel();
        $this->index    ??= new SpecIndexModel();
        $this->specs    ??= new SpecSchemaService();
    }

    /** Rebuilds both indexes for the given products (soft-deleted ones included). */
    public function reindexProducts(array $ids): int
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return 0;
        }
        $rows = $this->products->withDeleted()->whereIn('id', $ids)->findAll();
        $brandIds = array_values(array_unique(array_filter(array_map(static fn ($p) => (int) $p->brand_id, $rows))));
        $catIds   = array_values(array_unique(array_filter(array_map(static fn ($p) => (int) $p->category_id, $rows))));
        $brands = [];
        if ($brandIds !== []) {
            foreach ((new BrandModel())->whereIn('id', $brandIds)->findAll() as $b) {
                $brands[(int) $b->id] = (string) $b->name;
            }
        }
        $cats = [];
        if ($catIds !== []) {
            foreach ((new CategoryModel())->whereIn('id', $catIds)->findAll() as $c) {
                $cats[(int) $c->id] = trim(($c->name_ar ?? '') . ' ' . ($c->name_en ?? ''));
            }
        }

        $indexRows = [];
        $db = $this->products->db;
        $db->resetTransStatus();
        $db->transStart();
        foreach ($rows as $p) {
            $data = $p->getSpecData();
            $sub  = $p->subcategory ?? null;
            $specText = $data === []
                ? (string) json_encode($p->getSpecs(), JSON_UNESCAPED_UNICODE)
                : $this->specs->searchText((string) $p->type, $data, $sub);
            $this->products->builder()->where('id', (int) $p->id)->update(['search_text' => ArabicSearch::index(
                (string) $p->name,
                (string) ($brands[(int) $p->brand_id] ?? ''),
                $specText,
                (string) ($cats[(int) $p->category_id] ?? ''),
            )]);
            foreach ($this->specs->indexEntries((string) $p->type, $data, $sub) as $e) {
                $indexRows[] = ['product_id' => (int) $p->id, 'field_key' => $e['key'], 'value' => $e['value'], 'num' => $e['num']];
            }
        }
        $this->index->replaceFor(array_map(static fn ($p) => (int) $p->id, $rows), $indexRows);
        $db->transComplete();
        if (!$db->transStatus()) {
            throw new \RuntimeException('catalog reindex failed for products ' . implode(',', array_slice($ids, 0, 20)));
        }

        SnapshotService::markDirty();

        return count($rows);
    }

    /** Full rebuild in id order; safe to interrupt and re-run (each chunk is atomic). Returns products processed. */
    public function rebuildAll(int $chunk = 200, ?callable $progress = null): int
    {
        $last = 0;
        $total = 0;
        while (true) {
            $ids = array_map(
                static fn ($r) => (int) $r->id,
                $this->products->withDeleted()->select('id')->where('id >', $last)->orderBy('id', 'ASC')->findAll($chunk),
            );
            if ($ids === []) {
                break;
            }
            try {
                $total += $this->reindexProducts($ids);
            } catch (\Throwable $e) {
                throw new \RuntimeException('catalog reindex aborted in id range ' . $ids[0] . '-' . end($ids) . ': ' . $e->getMessage(), 0, $e);
            }
            $last = end($ids);
            if ($progress !== null) {
                $progress($total);
            }
        }

        return $total;
    }

    /**
     * Marks products stale after a taxonomy/schema change: search_text is cleared (the catalog search then
     * only matches the product name, so no outdated or newly private text stays searchable) and, when the
     * schema changed, their spec_index rows are dropped. The first $inline products are rebuilt now, the
     * rest by the cron task `search:reindex`.
     *
     * @param array<string,mixed> $where products column => value
     */
    public function invalidate(array $where, bool $dropSpecIndex, int $inline = 40): void
    {
        $this->products->builder()->where($where)->update(['search_text' => null]);
        SnapshotService::markDirty();
        if ($dropSpecIndex) {
            $this->index->builder()->whereIn('product_id', static function ($b) use ($where) {
                return $b->select('id')->from('products')->where($where);
            })->delete();
        }
        $this->reindexPending($inline);
    }

    /** Rebuilds up to $limit products whose search_text was cleared (NULL). */
    public function reindexPending(int $limit = 100): int
    {
        $rows = $this->products->withDeleted()->select('id')->where('search_text', null)->limit($limit)->findAll();

        return $this->reindexProducts(array_map(static fn ($r) => (int) $r->id, $rows));
    }
}
