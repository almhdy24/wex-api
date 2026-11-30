<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationFailedException;
use App\Models\CategoryModel;
use App\Models\ProductModel;
use App\Models\ProductTypeModel;
use App\Models\SpecFieldModel;
use App\Models\SpecOptionModel;

/** Admin CRUD / reorder / hide for product types and spec fields. */
class SpecCatalogService
{
    public const REINDEX_INLINE = 40;

    public function __construct(
        private ?ProductTypeModel $types = null,
        private ?SpecFieldModel $fields = null,
        private ?SpecOptionModel $options = null,
        private ?CategoryModel $categories = null,
        private ?ProductModel $products = null,
    ) {
        $this->types ??= new ProductTypeModel();
        $this->fields ??= new SpecFieldModel();
        $this->options ??= new SpecOptionModel();
        $this->categories ??= new CategoryModel();
    }

    // ---- product types
    public function listTypes(?int $categoryId = null): array
    {
        $b = $this->types;
        if ($categoryId !== null) {
            $b = $b->where('category_id', $categoryId);
        }
        return $b->orderBy('category_id', 'ASC')->orderBy('sort', 'ASC')->findAll();
    }

    public function createType(array $d): array
    {
        if (!$this->categories->find((int) $d['category_id'])) {
            throw new ValidationFailedException(['category_id' => 'الفئة غير موجودة']);
        }
        if ($this->types->where(['category_id' => $d['category_id'], 'key' => $d['key']])->first()) {
            throw new ValidationFailedException(['key' => 'هذا المعرّف مستخدم في هذه الفئة']);
        }
        $d += ['sort' => $this->nextSort($this->types->where('category_id', $d['category_id'])), 'is_active' => 1];
        $id = $this->types->insert($d);
        SpecSchemaService::flush();
        return $this->type((int) $id);
    }

    public function updateType(int $id, array $d): array
    {
        $cur = $this->type($id);
        if ($d !== []) {
            $this->types->update($id, $d);
            SpecSchemaService::flush();
            if (array_key_exists('is_active', $d) || array_key_exists('label_ar', $d)) {
                $this->reindexCategory((int) $cur['category_id']);
            }
        }
        return $this->type($id);
    }

    public function deleteType(int $id): void
    {
        $t = $this->type($id);
        $keys = array_merge([$t['key']], array_keys(array_filter(SpecSchemaService::SUBTYPE_ALIAS, static fn ($v) => $v === $t['key'])));
        if ($this->products()->withDeleted()->whereIn('subcategory', $keys)->countAllResults() > 0) {
            throw new ConflictException('هذا النوع مستخدم في منتجات. أخفِه بدل حذفه.');
        }
        $db = db_connect();
        $db->transStart();
        foreach ($this->fields->where('product_type_id', $id)->findAll() as $f) {
            $this->options->where('field_id', $f['id'])->delete();
            $this->fields->delete((int) $f['id']);
        }
        $this->types->delete($id);
        $db->transComplete();
        SpecSchemaService::flush();
    }

    public function reorderTypes(array $ids): array
    {
        return $this->reorder($this->types, $ids, 'النوع');
    }

    public function hideType(int $id, bool $hidden): array
    {
        return $this->updateType($id, ['is_active' => $hidden ? 0 : 1]);
    }

    // ---- fields
    public function listFields(?int $categoryId = null, ?int $typeId = null): array
    {
        $b = $this->fields;
        if ($categoryId !== null) {
            $b = $b->where('category_id', $categoryId);
        }
        if ($typeId !== null) {
            $b = $b->where('product_type_id', $typeId);
        }
        return $b->orderBy('category_id', 'ASC')->orderBy('sort', 'ASC')->findAll();
    }

    public function field(int $id): array
    {
        $f = $this->fields->find($id);
        if (!$f) {
            throw new NotFoundException('حقل المواصفات غير موجود');
        }
        return $f;
    }

    public function createField(array $d): array
    {
        if (!$this->categories->find((int) $d['category_id'])) {
            throw new ValidationFailedException(['category_id' => 'الفئة غير موجودة']);
        }
        $typeId = $d['product_type_id'] ?? null;
        if ($typeId !== null) {
            $t = $this->types->find((int) $typeId);
            if (!$t || (int) $t['category_id'] !== (int) $d['category_id']) {
                throw new ValidationFailedException(['product_type_id' => 'النوع لا يتبع هذه الفئة']);
            }
        }
        $this->assertVisibleWhen($d, null);
        $db = db_connect();
        $db->transStart();
        // key unique among category-wide fields and the fields of the same type
        $dupe = $this->fields->where(['category_id' => $d['category_id'], 'key' => $d['key']]);
        $dupe->groupStart()->where('product_type_id', null);
        if ($typeId !== null) {
            $dupe->orWhere('product_type_id', (int) $typeId);
        }
        $dupe->groupEnd();
        if ($dupe->first()) {
            $db->transComplete();
            throw new ValidationFailedException(['key' => 'هذا المعرّف مستخدم لحقل آخر في نفس النطاق']);
        }
        $scope = $this->fields->where('category_id', $d['category_id']);
        $typeId === null ? $scope->where('product_type_id', null) : $scope->where('product_type_id', (int) $typeId);
        $d += ['sort' => $this->nextSort($scope), 'is_active' => 1];
        $d['type_scope'] = $typeId === null ? 0 : (int) $typeId;
        try {
            $id = $this->fields->insert($d);
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException $e) {
            $db->transComplete();
            throw new ConflictException('يوجد حقل بنفس المعرّف في هذا النطاق.');
        }
        $db->transComplete();
        if (!$id) {
            throw new ConflictException('يوجد حقل بنفس المعرّف في هذا النطاق.');
        }
        SpecSchemaService::flush();
        return $this->field((int) $id);
    }

    public function updateField(int $id, array $d): array
    {
        $cur = $this->field($id);
        $min = array_key_exists('min_value', $d) ? $d['min_value'] : $cur['min_value'];
        $max = array_key_exists('max_value', $d) ? $d['max_value'] : $cur['max_value'];
        if ($min !== null && $max !== null && (float) $min > (float) $max) {
            throw new ValidationFailedException(['max_value' => lang('Catalog.req_minmax')]);
        }
        if (array_key_exists('visible_when', $d)) {
            $this->assertVisibleWhen($d + ['category_id' => $cur['category_id'], 'product_type_id' => $cur['product_type_id'], 'key' => $cur['key']], $cur);
        }
        if ($d !== []) {
            $this->fields->update($id, $d);
            if (array_key_exists('is_private', $d) || array_key_exists('is_active', $d) || array_key_exists('label_ar', $d) || array_key_exists('searchable', $d) || array_key_exists('filterable', $d) || array_key_exists('visible_when', $d)) {
                // public specs / search text are derived from the schema: reindex the category
                $this->reindexCategory((int) $cur['category_id']);
            }
            SpecSchemaService::flush();
        }
        return $this->field($id);
    }

    /** visible_when must reference another field of the same category scope and must not form a cycle. */
    private function assertVisibleWhen(array $d, ?array $cur): void
    {
        if (empty($d['visible_when'])) {
            return;
        }
        $w = json_decode((string) $d['visible_when'], true);
        $ref = (string) ($w['field'] ?? '');
        if ($ref === (string) $d['key']) {
            throw new ValidationFailedException(['visible_when' => lang('Catalog.req_visible_when')]);
        }
        $all = $this->fields->where('category_id', $d['category_id'])->findAll();
        $byKey = [];
        foreach ($all as $f) {
            if ($f['product_type_id'] === null || (int) $f['product_type_id'] === (int) ($d['product_type_id'] ?? 0)) {
                $byKey[$f['key']] = $f;
            }
        }
        if (!isset($byKey[$ref])) {
            throw new ValidationFailedException(['visible_when' => lang('Catalog.req_visible_when')]);
        }
        $seen = [(string) $d['key'] => true];
        $k = $ref;
        for ($i = 0; $i < 10 && $k !== ''; $i++) {
            if (isset($seen[$k])) {
                throw new ValidationFailedException(['visible_when' => lang('Catalog.req_visible_when')]);
            }
            $seen[$k] = true;
            $pw = isset($byKey[$k]['visible_when']) ? json_decode((string) $byKey[$k]['visible_when'], true) : null;
            $k = is_array($pw) ? (string) ($pw['field'] ?? '') : '';
        }
    }

    /**
     * Public specs / search text derive from the schema. One UPDATE clears search_text for the category
     * (the catalog search falls back to the product name meanwhile); the first batch is rebuilt now,
     * the rest by the cron task `search:reindex` (ProductService::reindexPending).
     */
    public function reindexCategory(int $categoryId): void
    {
        SpecSchemaService::flush();
        (new CatalogIndexService())->invalidate(['category_id' => $categoryId], true, self::REINDEX_INLINE);
    }

    public function deleteField(int $id): void
    {
        $f = $this->field($id);
        if ($this->products()->withDeleted()->where('category_id', $f['category_id'])->like('spec_data', '"' . $f['key'] . '":')->countAllResults() > 0) {
            throw new ConflictException('هذا الحقل مستخدم في منتجات. أخفِه بدل حذفه.');
        }
        $db = db_connect();
        $db->transStart();
        $this->options->where('field_id', $id)->delete();
        $this->fields->delete($id);
        $db->transComplete();
        SpecSchemaService::flush();
    }

    public function reorderFields(array $ids): array
    {
        return $this->reorder($this->fields, $ids, 'الحقل');
    }

    public function hideField(int $id, bool $hidden): array
    {
        return $this->updateField($id, ['is_active' => $hidden ? 0 : 1]);
    }

    private function type(int $id): array
    {
        $t = $this->types->find($id);
        if (!$t) {
            throw new NotFoundException('نوع المنتج غير موجود');
        }
        return $t;
    }

    private function products(): ProductModel
    {
        return $this->products ??= new ProductModel();
    }

    private function nextSort($builder): int
    {
        $row = $builder->orderBy('sort', 'DESC')->first();
        return (int) ($row['sort'] ?? 0) + 10;
    }

    /** Ids must exist and share one scope (category + type); assigns sort = position * 10. */
    private function reorder($model, array $ids, string $what): array
    {
        $rows = $model->whereIn('id', $ids)->findAll();
        if (count($rows) !== count($ids)) {
            throw new ValidationFailedException(['ids' => "قائمة تحوي $what غير موجود"]);
        }
        $scopes = array_unique(array_map(static fn ($r) => ($r['category_id'] ?? '') . '|' . ($r['product_type_id'] ?? ''), $rows));
        if (count($scopes) > 1) {
            throw new ValidationFailedException(['ids' => 'العناصر يجب أن تتبع نفس الفئة والنوع']);
        }
        $db = db_connect();
        $db->transStart();
        foreach (array_values($ids) as $i => $id) {
            $model->update($id, ['sort' => ($i + 1) * 10]);
        }
        $db->transComplete();
        SpecSchemaService::flush();
        return $model->whereIn('id', $ids)->orderBy('sort', 'ASC')->findAll();
    }
}
