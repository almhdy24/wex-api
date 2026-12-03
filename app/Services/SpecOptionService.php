<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SpecFieldType;
use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationFailedException;
use App\Libraries\SpecValidator;
use App\Models\ProductModel;
use App\Models\SpecFieldModel;
use App\Models\SpecOptionModel;

/**
 * Options of select / multiselect fields. The admin can add an option inline from the product
 * form (is_custom = 1); that path is idempotent (same label returns the existing option) and
 * serialised per field with a transaction + row lock, backed by UNIQUE(field_id, value).
 */
class SpecOptionService
{
    public const MAX_OPTIONS_PER_FIELD = 200;

    public function __construct(
        private ?SpecFieldModel $fields = null,
        private ?SpecOptionModel $options = null,
        private ?ProductModel $products = null,
    ) {
        $this->fields ??= new SpecFieldModel();
        $this->options ??= new SpecOptionModel();
    }

    /** @return array<int,array<string,mixed>> */
    public function list(int $fieldId): array
    {
        $this->field($fieldId);
        return $this->options->where('field_id', $fieldId)->orderBy('sort', 'ASC')->orderBy('id', 'ASC')->findAll();
    }

    /** @return array{option:array<string,mixed>,created:bool} */
    public function addCustom(int $fieldId, string $label): array
    {
        $field = $this->field($fieldId);
        if (!SpecFieldType::from((string) $field['type'])->hasOptions()) {
            throw new ValidationFailedException(['field' => 'هذا الحقل لا يقبل خيارات (ليس قائمة اختيار)']);
        }

        $label = self::cleanLabel($label);
        $db = db_connect();
        $db->transStart();
        $this->fields->lockForUpdate($fieldId);

        $all = $this->options->where('field_id', $fieldId)->findAll();
        $norm = self::dupKey($label);
        foreach ($all as $o) {
            if (self::dupKey((string) $o['label_ar']) === $norm) {
                $db->transComplete();
                if (!(int) $o['is_active']) {
                    throw new ConflictException(lang('Catalog.opt_exists_hidden'));
                }
                return ['option' => $o, 'created' => false];
            }
        }
        if (count($all) >= self::MAX_OPTIONS_PER_FIELD) {
            $db->transComplete();
            throw new ValidationFailedException(['label_ar' => sprintf(lang('Catalog.opt_cap'), self::MAX_OPTIONS_PER_FIELD)]);
        }

        $taken = array_column($all, 'value');
        $value = self::makeValue($label, $taken);
        $max = $this->options->where('field_id', $fieldId)->orderBy('sort', 'DESC')->first();
        $id = $this->options->insert([
            'field_id' => $fieldId, 'value' => $value, 'label_ar' => $label,
            'sort' => (int) ($max['sort'] ?? 0) + 10, 'is_active' => 1, 'is_custom' => 1,
        ]);
        $db->transComplete();
        if (!$db->transStatus() || !$id) {
            throw new ConflictException('تعذّر إضافة الخيار الآن، أعد المحاولة.');
        }
        SpecSchemaService::flush();
        return ['option' => $this->options->find((int) $id), 'created' => true];
    }

    /** @param array<string,mixed> $data label_ar|sort|is_active */
    public function update(int $optionId, array $data): array
    {
        $opt = $this->option($optionId);
        if (isset($data['label_ar'])) {
            $data['label_ar'] = self::cleanLabel((string) $data['label_ar']);
            $norm = self::dupKey($data['label_ar']);
            foreach ($this->options->where('field_id', $opt['field_id'])->where('id !=', $optionId)->findAll() as $o) {
                if (self::dupKey((string) $o['label_ar']) === $norm) {
                    throw new ConflictException(lang('Catalog.opt_dupe'));
                }
            }
        }
        if ($data !== []) {
            $this->options->update($optionId, $data);
            SpecSchemaService::flush();
            if (isset($data['label_ar']) || isset($data['is_active'])) {
                $field = $this->field((int) $opt['field_id']);
                (new SpecCatalogService())->reindexCategory((int) $field['category_id']);
            }
        }
        return $this->options->find((int) $opt['id']);
    }

    public function hide(int $optionId, bool $hidden): array
    {
        return $this->update($optionId, ['is_active' => $hidden ? 0 : 1]);
    }

    public function delete(int $optionId): void
    {
        $opt = $this->option($optionId);
        $field = $this->field((int) $opt['field_id']);
        if ($this->valueInUse((int) $field['category_id'], (string) $opt['value'])) {
            throw new ConflictException('هذا الخيار مستخدم في منتجات. أخفِه بدل حذفه.');
        }
        $this->options->delete($optionId);
        SpecSchemaService::flush();
    }

    /** @param int[] $ids new order of the options of one field */
    public function reorder(int $fieldId, array $ids): array
    {
        $this->field($fieldId);
        $own = array_map('intval', array_column($this->options->where('field_id', $fieldId)->findAll(), 'id'));
        if (array_diff($ids, $own) !== []) {
            throw new ValidationFailedException(['ids' => 'قائمة تحوي خيارات لا تتبع هذا الحقل']);
        }
        $db = db_connect();
        $db->transStart();
        $this->fields->lockForUpdate($fieldId);
        foreach (array_values($ids) as $i => $id) {
            $this->options->update($id, ['sort' => ($i + 1) * 10]);
        }
        $db->transComplete();
        SpecSchemaService::flush();
        return $this->list($fieldId);
    }

    /** Conservative usage test: any live product of the category storing this value in spec_data. */
    private function valueInUse(int $categoryId, string $value): bool
    {
        $products = $this->products ??= new ProductModel();
        return $products->withDeleted()->where('category_id', $categoryId)->like('spec_data', '"' . $value . '"')->countAllResults() > 0;
    }

    /** Strips tags, control / zero-width / bidi marks, collapses whitespace. */
    public static function cleanLabel(string $label): string
    {
        $label = self::sanitize($label);
        if ($label === '' || mb_strlen($label) > 60) {
            throw new ValidationFailedException(['label_ar' => lang('Catalog.req_option_label')]);
        }
        return $label;
    }

    private static function sanitize(string $label): string
    {
        $label = strip_tags($label);
        // line breaks / tabs separate words; then drop control + invisible marks but keep ZWNJ / ZWJ (needed by Arabic/Persian)
        $label = (string) preg_replace('/[\r\n\t\x0B\f\x{2028}\x{2029}]+/u', ' ', $label);
        $label = (string) preg_replace('/(?![\x{200C}\x{200D}])[\p{C}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}\x{FEFF}]/u', '', $label);
        return trim((string) preg_replace('/\s+/u', ' ', $label));
    }

    /** Comparison key: Arabic-normalized (hamza/taa marbuta/digits/tashkeel), case-insensitive. */
    public static function dupKey(string $label): string
    {
        return str_replace(' ', '', \App\Libraries\ArabicSearch::normalize($label));
    }

    /** ASCII slug of the label, or a stable hash for Arabic text; unique among $taken; never "other". */
    public static function makeValue(string $label, array $taken): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($label)), '_');
        $base = $slug !== '' ? substr($slug, 0, 40) : 'c_' . substr(sha1($label), 0, 10);
        if ($base === SpecValidator::OTHER) {
            $base = 'other_opt';
        }
        $value = $base;
        for ($i = 2; in_array($value, $taken, true); $i++) {
            $value = $base . '_' . $i;
        }
        return $value;
    }

    private function field(int $id): array
    {
        $f = $this->fields->find($id);
        if (!$f) {
            throw new NotFoundException('حقل المواصفات غير موجود');
        }
        return $f;
    }

    private function option(int $id): array
    {
        $o = $this->options->find($id);
        if (!$o) {
            throw new NotFoundException('الخيار غير موجود');
        }
        return $o;
    }
}
