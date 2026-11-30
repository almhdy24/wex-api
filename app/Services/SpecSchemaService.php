<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ConditionGrade;
use App\Enums\ProductStatus;
use App\Enums\SpecFieldType;
use App\Libraries\SpecSchema;
use App\Libraries\SpecValidator;
use App\Models\CategoryModel;
use App\Models\ProductTypeModel;
use App\Models\SpecFieldModel;
use App\Models\SpecOptionModel;

/**
 * Loads the product spec schema (category / product type) from the engine tables, cached, and
 * answers validate / clean / label-map / chips for the product pipeline.
 *
 * Legacy fallback: when the tables are missing or have no fields the code-defined
 * App\Libraries\SpecSchema is used unchanged, so a DB that is behind migrations keeps working.
 *
 * product.type (laptop|phone|accessory) maps to a category slug; product.subcategory is a
 * product_types.key of the accessories category (legacy subtype values are aliased).
 */
class SpecSchemaService
{
    public const CACHE_KEY = 'spec_schema_v2_catalog';
    public const CACHE_TTL = 600;

    public const TYPE_CATEGORY = ['laptop' => 'laptops', 'phone' => 'phones', 'accessory' => 'accessories'];
    public const SUBTYPE_ALIAS = ['charger_cable' => 'charger', 'bags_cases' => 'bag_case', 'storage_memory' => 'flash_drive'];

    /** Customer-facing rows composed of several fields (kept identical to the legacy label map). */
    private const COMPOSITES = [
        'المعالج'         => ['keys' => ['cpu_family', 'cpu_gen', 'cpu_model'], 'sep' => ' · '],
        'الرام'           => ['keys' => ['ram_gb', 'ram_type'], 'sep' => ' '],
        'التخزين'         => ['keys' => ['storage_gb', 'storage_type'], 'sep' => ' '],
        'بطاقة الرسوميات' => ['keys' => ['gpu_kind', 'gpu_model'], 'sep' => ' '],
        'الشاشة'          => ['keys' => ['screen_inch', 'resolution'], 'sep' => ' '],
    ];

    /** @var array<string,mixed>|null per-request memo of the raw catalog */
    private static ?array $memo = null;
    /** @var array<string,?array> */
    private static array $schemaMemo = [];

    public function __construct(
        private ?CategoryModel $categories = null,
        private ?ProductTypeModel $types = null,
        private ?SpecFieldModel $fields = null,
        private ?SpecOptionModel $options = null,
    ) {
    }

    /** Drops every cache layer; called after any admin change to types/fields/options. */
    public static function flush(): void
    {
        self::$memo = null;
        self::$schemaMemo = [];
        try {
            cache()->delete(self::CACHE_KEY);
        } catch (\Throwable) {
            // cache is an optimisation only
        }
    }

    // ------------------------------------------------------------------ catalog

    /**
     * @return array{active:bool,categories:array<string,array{id:int,slug:string,types:array,fields:array}>}
     */
    public function catalog(): array
    {
        if (self::$memo !== null) {
            return self::$memo;
        }
        try {
            $hit = cache(self::CACHE_KEY);
        } catch (\Throwable) {
            $hit = null;
        }
        if (is_array($hit) && isset($hit['categories'])) {
            return self::$memo = $hit;
        }
        $cat = $this->load();
        try {
            // an empty (legacy-fallback) catalog is cached briefly so a fresh migration/seed shows up quickly
            cache()->save(self::CACHE_KEY, $cat, $cat['active'] ? self::CACHE_TTL : 30);
        } catch (\Throwable) {
        }
        return self::$memo = $cat;
    }

    private function load(): array
    {
        $out = ['active' => false, 'categories' => []];
        $db = \Config\Database::connect();
        if (!$db->tableExists('spec_fields') || !$db->tableExists('product_types') || !$db->tableExists('spec_options')) {
            return $out;
        }
        $fields = ($this->fields ??= new SpecFieldModel())->orderBy('sort', 'ASC')->orderBy('id', 'ASC')->findAll();
        if ($fields === []) {
            return $out;
        }
        $opts = [];
        foreach (($this->options ??= new SpecOptionModel())->orderBy('sort', 'ASC')->orderBy('id', 'ASC')->findAll() as $o) {
            $opts[(int) $o['field_id']][] = [
                'id' => (int) $o['id'], 'value' => (string) $o['value'], 'label' => (string) $o['label_ar'],
                'is_active' => (bool) $o['is_active'], 'is_custom' => (bool) $o['is_custom'],
            ];
        }
        $cats = [];
        foreach (($this->categories ??= new CategoryModel())->asArray()->findAll() as $c) {
            $cats[(int) $c['id']] = ['id' => (int) $c['id'], 'slug' => (string) $c['slug'], 'name' => (string) $c['name_ar'], 'types' => [], 'fields' => []];
        }
        $typeKeyById = [];
        foreach (($this->types ??= new ProductTypeModel())->orderBy('sort', 'ASC')->orderBy('id', 'ASC')->findAll() as $t) {
            $cid = (int) $t['category_id'];
            if (!isset($cats[$cid])) {
                continue;
            }
            $typeKeyById[(int) $t['id']] = $t['key'];
            $cats[$cid]['types'][$t['key']] = [
                'id' => (int) $t['id'], 'key' => (string) $t['key'], 'label' => (string) $t['label_ar'],
                'icon' => $t['icon'], 'sort' => (int) $t['sort'], 'is_active' => (bool) $t['is_active'],
            ];
        }
        foreach ($fields as $f) {
            $cid = (int) $f['category_id'];
            if (!isset($cats[$cid])) {
                continue;
            }
            $cats[$cid]['fields'][] = self::shapeField($f, $opts[(int) $f['id']] ?? [], $f['product_type_id'] !== null ? ($typeKeyById[(int) $f['product_type_id']] ?? null) : null);
        }
        foreach ($cats as $c) {
            $out['categories'][$c['slug']] = $c;
        }
        $out['active'] = true;
        return $out;
    }

    private static function shapeField(array $f, array $options, ?string $typeKey): array
    {
        $type = SpecFieldType::tryFrom((string) $f['type']) ?? SpecFieldType::Text;
        $when = null;
        if (!empty($f['visible_when'])) {
            $w = json_decode((string) $f['visible_when'], true);
            $when = is_array($w) && isset($w['field'], $w['in']) && is_array($w['in']) ? ['field' => (string) $w['field'], 'in' => array_map('strval', $w['in'])] : null;
        }
        return [
            'id'           => (int) $f['id'],
            'key'          => (string) $f['key'],
            'label'        => (string) $f['label_ar'],
            'type'         => $type->value,
            'unit'         => $f['unit'] !== null && $f['unit'] !== '' ? (string) $f['unit'] : null,
            'group'        => (string) ($f['group_key'] ?? 'extra'),
            'required'     => (bool) $f['required'],
            'filterable'   => (bool) $f['filterable'],
            'searchable'   => (bool) $f['searchable'],
            'show_on_card' => (bool) $f['show_on_card'],
            'sort'         => (int) $f['sort'],
            'help'         => $f['help_ar'] ?? null,
            'allow_other'  => (bool) $f['allow_other'],
            'is_active'    => (bool) $f['is_active'],
            'is_private'   => (bool) ($f['is_private'] ?? 0),
            'min'          => $f['min_value'] !== null ? (float) $f['min_value'] + 0 : null,
            'max'          => $f['max_value'] !== null ? (float) $f['max_value'] + 0 : null,
            'max_length'   => $f['max_length'] !== null ? (int) $f['max_length'] : null,
            'when'         => $when,
            'product_type' => $typeKey,
            'options'      => $options,
        ];
    }

    public function isActive(): bool
    {
        return $this->catalog()['active'];
    }

    // ------------------------------------------------------------------ resolution

    /** True when $typeKey names a known product type that is hidden (is_active = 0). */
    public function isHiddenType(string $typeKey): bool
    {
        $k = self::resolveSubtype($typeKey);
        foreach ($this->catalog()['categories'] as $c) {
            if (isset($c['types'][$k])) {
                return !$c['types'][$k]['is_active'];
            }
        }
        return false;
    }

    public static function categorySlugFor(string $legacyType): ?string
    {
        return self::TYPE_CATEGORY[$legacyType] ?? null;
    }

    public static function resolveSubtype(?string $subtype): ?string
    {
        $subtype = $subtype !== null && $subtype !== '' ? $subtype : null;
        return $subtype !== null ? (self::SUBTYPE_ALIAS[$subtype] ?? $subtype) : null;
    }

    /** Valid `subcategory` values: legacy values plus every product type of the accessories category. */
    public function subtypeValues(): array
    {
        $vals = SpecSchema::subtypeValues();
        if ($this->isActive()) {
            $acc = $this->catalog()['categories']['accessories']['types'] ?? [];
            $vals = array_values(array_unique(array_merge($vals, array_keys($acc))));
        }
        return $vals;
    }

    /**
     * Effective internal schema for a product (all fields, inactive/private included, so existing
     * data stays valid). null = engine inactive / unknown type -> caller uses the legacy schema.
     *
     * @return array{type:string,category:string,subtype:?string,label:string,fields:array}|null
     */
    public function schemaFor(string $legacyType, ?string $subtype = null): ?array
    {
        $memoKey = $legacyType . '|' . ($subtype ?? '');
        if (array_key_exists($memoKey, self::$schemaMemo)) {
            return self::$schemaMemo[$memoKey];
        }
        $slug = self::TYPE_CATEGORY[$legacyType] ?? null;
        $cat = $slug !== null ? ($this->catalog()['categories'][$slug] ?? null) : null;
        if ($cat === null || $cat['fields'] === []) {
            return self::$schemaMemo[$memoKey] = null;
        }
        return self::$schemaMemo[$memoKey] = $this->compose($cat, $legacyType, self::resolveSubtype($subtype));
    }

    private function compose(array $cat, string $legacyType, ?string $subtype): array
    {
        $fields = [];
        $seen = [];
        $add = static function (array $f, bool $relax) use (&$fields, &$seen): void {
            if (isset($seen[$f['key']])) {
                return;
            }
            $seen[$f['key']] = true;
            if ($relax) {
                $f['required'] = false;
            }
            $fields[] = $f;
        };
        $wanted = $subtype !== null && isset($cat['types'][$subtype]) ? $subtype : null;
        // category-wide fields first, then the product type's own (type fields win key clashes: see below)
        $typeFields = [];
        foreach ($cat['fields'] as $f) {
            if ($f['product_type'] === null) {
                continue;
            }
            if ($wanted !== null && $f['product_type'] === $wanted) {
                $typeFields[] = $f;
            }
        }
        $typeKeys = array_column($typeFields, 'key');
        foreach ($cat['fields'] as $f) {
            if ($f['product_type'] === null && !($wanted !== null && in_array($f['key'], $typeKeys, true))) {
                $add($f, false);
            }
        }
        foreach ($typeFields as $f) {
            $add($f, false);
        }
        usort($fields, static fn ($a, $b) => [$a['product_type'] !== null, $a['sort']] <=> [$b['product_type'] !== null, $b['sort']]);
        return [
            'type' => $legacyType, 'category' => $cat['slug'], 'subtype' => $wanted,
            'label' => $cat['name'], 'fields' => $fields,
        ];
    }

    // ------------------------------------------------------------------ product pipeline facade

    /** @return array<string,string> */
    public function validate(string $type, array $data, bool $draft = false, ?string $condition = null, ?string $subtype = null, array $existing = []): array
    {
        $schema = $this->schemaFor($type, $subtype);
        return $schema === null
            ? SpecSchema::validate($type, $data, $draft, $condition)
            : SpecValidator::validate($schema, $data, $draft, $existing);
    }

    public function clean(string $type, array $data, ?string $condition = null, ?string $subtype = null): array
    {
        $schema = $this->schemaFor($type, $subtype);
        return $schema === null ? SpecSchema::clean($type, $data, $condition) : SpecValidator::clean($schema, $data);
    }

    /** Customer-facing "label => value" map; private fields are never included. */
    public function labelMap(string $type, array $data, ?string $subtype = null): array
    {
        $schema = $this->schemaFor($type, $subtype);
        if ($schema === null) {
            return SpecSchema::labelMap($type, $data);
        }
        $byKey = [];
        foreach ($schema['fields'] as $f) {
            $byKey[$f['key']] = $f;
        }
        $shown = static fn (array $f): bool => !$f['is_private'] && $f['is_active'];
        $map = [];
        $done = [];
        foreach ($schema['fields'] as $f) {
            if (isset($done[$f['key']]) || !$shown($f) || !$this->visible($f, $data)) {
                continue;
            }
            foreach (self::COMPOSITES as $label => $c) {
                if (!in_array($f['key'], $c['keys'], true)) {
                    continue;
                }
                $parts = [];
                foreach ($c['keys'] as $k) {
                    $done[$k] = true;
                    if (isset($byKey[$k]) && $shown($byKey[$k]) && $this->visible($byKey[$k], $data) && ($t = $this->formatValue($byKey[$k], $data)) !== '') {
                        $parts[] = $t;
                    }
                }
                if ($parts !== []) {
                    $map[$label] = implode($c['sep'], $parts);
                }
                continue 2;
            }
            $text = $this->formatValue($f, $data);
            if ($text !== '') {
                $map[$f['label']] = $text;
            }
        }
        return $map;
    }

    /** @return string[] values of show_on_card fields in schema order. */
    public function chips(string $type, array $data, ?string $subtype = null): array
    {
        $schema = $this->schemaFor($type, $subtype);
        if ($schema === null) {
            return SpecSchema::chips($type, $data);
        }
        $out = [];
        foreach ($schema['fields'] as $f) {
            if (!$f['show_on_card'] || $f['is_private'] || !$f['is_active'] || !$this->visible($f, $data)) {
                continue;
            }
            $text = $this->formatValue($f, $data);
            if ($text !== '') {
                $text = preg_replace('/\s*\(.*?\)/u', '', $text);                 // "SSD (SATA)" -> "SSD"
                $text = preg_replace('/^(Core|Apple)\s+/', '', $text);             // "Core i5" -> "i5"
                $out[] = preg_replace('/\s+(GB|TB)$/', '$1', $text);
            }
        }
        // legacy chip shape: "256GB" + "SSD" -> "256GB SSD"
        $joined = [];
        foreach ($out as $c) {
            if ($joined !== [] && preg_match('/^(SSD|NVMe|HDD|eMMC)(،.*)?$/', $c) && preg_match('/(GB|TB)$/', end($joined))) {
                $joined[count($joined) - 1] .= ' ' . $c;
            } else {
                $joined[] = $c;
            }
        }
        return array_slice($joined, 0, 4);
    }

    /** Removes private spec values (IMEI, ...) from stored data before it can reach a public response. */
    public function stripPrivate(string $type, array $data, ?string $subtype = null): array
    {
        $schema = $this->schemaFor($type, $subtype);
        if ($schema === null) {
            return $data;
        }
        foreach ($schema['fields'] as $f) {
            if ($f['is_private']) {
                unset($data[$f['key']], $data[$f['key'] . SpecValidator::OTHER_SUFFIX]);
            }
        }
        return $data;
    }

    /**
     * Rows for the spec_index table: one per (filterable, public, active, visible) field value.
     * Private fields are never indexed.
     *
     * @return list<array{key:string,value:string,num:?float}>
     */
    public function indexEntries(string $type, array $data, ?string $subtype = null): array
    {
        $schema = $this->schemaFor($type, $subtype);
        if ($schema === null) {
            return [];
        }
        $out = [];
        foreach ($schema['fields'] as $f) {
            if (!$f['filterable'] || $f['is_private'] || !$f['is_active'] || !$this->visible($f, $data)) {
                continue;
            }
            $v = $data[$f['key']] ?? null;
            if ($v === null || $v === '' || $v === []) {
                continue;
            }
            $add = static function (string $val, ?float $num = null) use (&$out, $f): void {
                $out[$f['key'] . "\0" . $val] = ['key' => $f['key'], 'value' => mb_substr($val, 0, 120), 'num' => $num];
            };
            switch (SpecFieldType::tryFrom($f['type'])) {
                case SpecFieldType::Select:
                    if (is_scalar($v) && (string) $v !== SpecValidator::OTHER) {
                        $add((string) $v);
                    }
                    break;
                case SpecFieldType::Multiselect:
                    foreach (is_array($v) ? $v : [$v] as $x) {
                        if (is_scalar($x) && (string) $x !== '' && (string) $x !== SpecValidator::OTHER) {
                            $add((string) $x);
                        }
                    }
                    break;
                case SpecFieldType::Boolean:
                    $b = SpecValidator::toBool($v);
                    if ($b !== null) {
                        $add($b ? '1' : '0');
                    }
                    break;
                case SpecFieldType::Number:
                    if (is_numeric($v)) {
                        $add((string) ((float) $v + 0), (float) $v);
                    }
                    break;
                case SpecFieldType::Range:
                    if (is_array($v) && isset($v['min']) && is_numeric($v['min'])) {
                        $add((string) ((float) $v['min'] + 0), (float) $v['min']);
                    }
                    break;
                default:
                    break;
            }
        }
        return array_values($out);
    }

    /**
     * Search text of the structured specs: the model plus every searchable, public, active, visible field.
     * Private fields are never included. Legacy products (no schema) fall back to their public label map.
     */
    public function searchText(string $type, array $data, ?string $subtype = null): string
    {
        $schema = $this->schemaFor($type, $subtype);
        if ($schema === null) {
            return implode(' ', SpecSchema::labelMap($type, $data));
        }
        $parts = [];
        foreach ($schema['fields'] as $f) {
            if ($f['is_private'] || !$f['is_active'] || !$this->visible($f, $data)) {
                continue;
            }
            if (!$f['searchable'] && $f['key'] !== 'model') {
                continue;
            }
            $t = $this->formatValue($f, $data);
            if ($t !== '') {
                $parts[] = $t;
            }
        }
        return implode(' ', $parts);
    }

    /**
     * Public comparison cells keyed by field key (private/inactive/hidden fields excluded).
     * Legacy products without a schema contribute label-keyed cells.
     *
     * @return array<string,array{label:string,group:string,unit:?string,order:int,display:string,raw:string}>
     */
    public function comparable(string $type, array $data, ?string $subtype = null): array
    {
        $schema = $this->schemaFor($type, $subtype);
        $out = [];
        if ($schema === null) {
            foreach (SpecSchema::labelMap($type, $data) as $label => $text) {
                $out['legacy:' . $label] = ['label' => (string) $label, 'group' => 'extra', 'unit' => null, 'order' => 9999 + count($out), 'display' => (string) $text, 'raw' => (string) $text];
            }
            return $out;
        }
        foreach ($schema['fields'] as $i => $f) {
            if ($f['is_private'] || !$f['is_active'] || !$this->visible($f, $data)) {
                continue;
            }
            $text = $this->formatValue($f, $data);
            if ($text === '') {
                continue;
            }
            $v = $data[$f['key']] ?? null;
            if (is_array($v) && array_is_list($v)) {
                $v = array_map('strval', array_filter($v, 'is_scalar'));
                sort($v);
            }
            $out[$f['key']] = [
                'label' => $f['label'], 'group' => $f['group'], 'unit' => $f['unit'], 'order' => $i,
                'display' => $text, 'raw' => is_scalar($v) ? (string) $v : (string) json_encode($v, JSON_UNESCAPED_UNICODE),
            ];
        }
        return $out;
    }

    /**
     * Filterable, public, active fields for a category slug (optionally one legacy type / product type key),
     * deduplicated by key.
     *
     * @return list<array<string,mixed>>
     */
    public function filterableFields(?string $categorySlug, ?string $typeKey = null): array
    {
        $out = [];
        foreach ($this->catalog()['categories'] as $slug => $cat) {
            if ($categorySlug !== null && $slug !== $categorySlug) {
                continue;
            }
            foreach ($cat['fields'] as $f) {
                if (!$f['filterable'] || $f['is_private'] || !$f['is_active']) {
                    continue;
                }
                if ($typeKey !== null && $f['product_type'] !== null && $f['product_type'] !== self::resolveSubtype($typeKey)) {
                    continue;
                }
                $out[$f['key']] ??= $f;
            }
        }
        return array_values($out);
    }

    private function visible(array $f, array $data): bool
    {
        if (empty($f['when'])) {
            return true;
        }
        $cur = $data[$f['when']['field']] ?? null;
        return (is_scalar($cur) || $cur === null) && in_array((string) $cur, $f['when']['in'], true);
    }

    private function optionLabel(array $f, string $value, array $data): string
    {
        if ($value === SpecValidator::OTHER && $f['allow_other']) {
            $ot = $data[$f['key'] . SpecValidator::OTHER_SUFFIX] ?? null;
            return is_string($ot) && trim($ot) !== '' ? trim($ot) : lang('Catalog.other_option');
        }
        foreach ($f['options'] as $o) {
            if ($o['value'] === $value) {
                return $o['label'];
            }
        }
        return $value;
    }

    private function formatValue(array $f, array $data): string
    {
        $v = $data[$f['key']] ?? null;
        if ($v === null || $v === '' || $v === []) {
            return '';
        }
        switch (SpecFieldType::tryFrom($f['type'])) {
            case SpecFieldType::Select:
                return is_scalar($v) ? $this->optionLabel($f, (string) $v, $data) : '';
            case SpecFieldType::Multiselect:
                $list = is_array($v) ? $v : [$v];
                return implode('، ', array_map(fn ($x) => $this->optionLabel($f, (string) $x, $data), array_filter($list, 'is_scalar')));
            case SpecFieldType::Boolean:
                $b = SpecValidator::toBool($v);
                return $b === null ? '' : lang($b ? 'Catalog.yes' : 'Catalog.no');
            case SpecFieldType::Range:
                return is_array($v) ? trim(($v['min'] ?? '') . ' - ' . ($v['max'] ?? '') . ' ' . ($f['unit'] ?? '')) : '';
            case SpecFieldType::Number:
                return is_scalar($v) ? trim($v . ' ' . ($f['unit'] ?? '')) : '';
            default:
                return is_scalar($v) ? trim((string) $v) : '';
        }
    }

    // ------------------------------------------------------------------ public / admin views

    /**
     * Response of GET /spec-schema. Legacy item shape (type,label,icon,hint_images,subtypes,fields,display)
     * extended with v2 field attributes. Falls back to the legacy schema when the engine is empty.
     *
     * @return array<int,array<string,mixed>>
     */
    public function publicSchemas(?string $category = null, ?string $typeKey = null, bool $admin = false): array
    {
        $legacyType = null;
        $subtype = null;
        if ($typeKey !== null && $typeKey !== '') {
            if (isset(self::TYPE_CATEGORY[$typeKey])) {
                $legacyType = $typeKey;
            } else {
                $subtype = self::resolveSubtype($typeKey);
                $legacyType = 'accessory';
                foreach ($this->catalog()['categories'] as $slug => $c) {
                    if (isset($c['types'][$subtype]) && ($lt = array_search($slug, self::TYPE_CATEGORY, true)) !== false) {
                        $legacyType = $lt;
                    }
                }
            }
        }
        if ($category !== null && $category !== '' && $legacyType === null) {
            $legacyType = array_search($category, self::TYPE_CATEGORY, true) ?: null;
            if ($legacyType === null) {
                return [];
            }
        }

        $out = [];
        foreach (array_keys(self::TYPE_CATEGORY) as $lt) {
            if ($legacyType !== null && $lt !== $legacyType) {
                continue;
            }
            $schema = $this->schemaFor($lt, $subtype);
            if ($schema === null) {
                $legacy = SpecSchema::forType($lt);
                if ($legacy !== null) {
                    $out[] = $legacy + ['source' => 'legacy'];
                }
                continue;
            }
            $out[] = $this->present($schema, $admin, $subtype === null);
        }
        return $out;
    }

    public static function meta(): array
    {
        return [
            'condition_grades' => ConditionGrade::describe(),
            'statuses'         => ProductStatus::values(),
            'field_types'      => SpecFieldType::values(),
        ];
    }

    private function present(array $schema, bool $admin, bool $withTypes): array
    {
        $cat = $this->catalog()['categories'][$schema['category']];
        $legacy = SpecSchema::forType($schema['type']) ?? [];
        $fields = [];
        foreach ($schema['fields'] as $f) {
            if (!$admin && (!$f['is_active'] || $f['is_private'])) {
                continue;
            }
            $fields[] = $this->presentField($f, $admin);
        }
        $item = [
            'type'        => $schema['type'],
            'category'    => $schema['category'],
            'subtype'     => $schema['subtype'],
            'label'       => $legacy['label'] ?? $schema['label'],
            'icon'        => $legacy['icon'] ?? $schema['type'],
            'hint_images' => $legacy['hint_images'] ?? null,
            'source'      => 'db',
            'fields'      => $fields,
            'display'     => $this->displayRows($fields),
        ];
        if ($schema['type'] === 'accessory') {
            $item['subtypes'] = [];
            foreach ($cat['types'] as $t) {
                if (!$admin && !$t['is_active']) {
                    continue;
                }
                $item['subtypes'][] = ['value' => $t['key'], 'label' => $t['label']] + ($admin ? ['id' => $t['id'], 'is_active' => $t['is_active']] : []);
            }
        }
        if ($withTypes && $cat['types'] !== []) {
            // per-type field lists so a form can switch type without another request
            $item['types'] = [];
            foreach ($cat['types'] as $t) {
                if (!$admin && !$t['is_active']) {
                    continue;
                }
                $ts = $this->schemaFor($schema['type'], $t['key']);
                $tf = [];
                foreach ($ts['fields'] ?? [] as $f) {
                    if (($admin || ($f['is_active'] && !$f['is_private']))) {
                        $tf[] = $this->presentField($f, $admin);
                    }
                }
                $item['types'][] = ['key' => $t['key'], 'label' => $t['label'], 'icon' => $t['icon'], 'fields' => $tf];
            }
        }
        return $item;
    }

    private function presentField(array $f, bool $admin): array
    {
        $opts = [];
        foreach ($f['options'] as $o) {
            if (!$admin && !$o['is_active']) {
                continue;
            }
            $row = ['value' => $o['value'], 'label' => $o['label'], 'is_custom' => $o['is_custom']];
            if ($admin) {
                $row += ['id' => $o['id'], 'is_active' => $o['is_active']];
            }
            $opts[] = $row;
        }
        $type = SpecFieldType::from($f['type']);
        $row = [
            'key' => $f['key'], 'label' => $f['label'], 'type' => $f['type'],
            'input' => $type->legacyInput(count($opts)), 'options' => $opts, 'unit' => $f['unit'],
            'required' => $f['required'], 'filterable' => $f['filterable'], 'searchable' => $f['searchable'],
            'show_on_card' => $f['show_on_card'], 'group' => $f['group'], 'help' => $f['help'],
            'allow_other' => $f['allow_other'], 'sort' => $f['sort'], 'product_type' => $f['product_type'],
        ];
        if ($f['min'] !== null) {
            $row['min'] = $f['min'];
        }
        if ($f['max'] !== null) {
            $row['max'] = $f['max'];
        }
        if ($f['max_length'] !== null && !$type->hasOptions()) {
            $row['max_length'] = $f['max_length'];
        }
        if ($f['when'] !== null) {
            $row['when'] = $f['when'];
        }
        if ($admin) {
            $row += ['id' => $f['id'], 'is_active' => $f['is_active'], 'is_private' => $f['is_private']];
        }
        return $row;
    }

    /** Legacy-compatible display rows derived from the field flags. */
    private function displayRows(array $fields): array
    {
        $rows = [];
        $card = 0;
        foreach ($fields as $f) {
            if (!empty($f['is_private'])) {
                continue;
            }
            $row = ['label' => $f['label'], 'icon' => $f['key'], 'value' => '{' . $f['key'] . '}'];
            if ($f['show_on_card'] && $card < 3) {
                $row['chip'] = '{' . $f['key'] . '}';
                $row['card'] = ++$card;
            }
            $rows[] = $row;
        }
        return $rows;
    }
}
