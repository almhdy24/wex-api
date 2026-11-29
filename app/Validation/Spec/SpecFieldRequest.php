<?php

declare(strict_types=1);

namespace App\Validation\Spec;

use App\Enums\SpecFieldType;

/** POST/PUT/PATCH /admin/spec-fields (key, category and product type are immutable after create). */
final class SpecFieldRequest extends SpecRequest
{
    protected function rules(array $b, bool $partial): array
    {
        $out = [];
        if (!$partial) {
            $cid = $this->int($b, 'category_id', 1, PHP_INT_MAX);
            if ($cid === null) {
                $this->errors['category_id'] ??= lang('Catalog.req_category');
            }
            $out['category_id'] = $cid;
            $out['product_type_id'] = $this->int($b, 'product_type_id', 1, PHP_INT_MAX);
            $out['key'] = $this->key($b, 'key', false);
            if (isset($out['key']) && str_ends_with($out['key'], '_other')) {
                $this->errors['key'] = lang('Catalog.req_key_reserved');
            }
        } else {
            foreach (['key', 'category_id', 'product_type_id', 'type'] as $locked) {
                if (array_key_exists($locked, $b)) {
                    $this->errors[$locked] = lang('Catalog.req_locked');
                }
            }
        }
        if (!$partial) {
            $t = $b['type'] ?? null;
            $enum = is_string($t) ? SpecFieldType::tryFrom($t) : null;
            if ($enum === null) {
                $this->errors['type'] = lang('Catalog.req_field_type');
            } else {
                $out['type'] = $enum->value;
            }
        }
        $strs = [
            'label_ar'  => $this->str($b, 'label_ar', 120, true, $partial, lang('Catalog.req_field_label')),
            'unit'      => $this->str($b, 'unit', 20, false, $partial, lang('Catalog.req_unit')),
            'group_key' => $this->str($b, 'group_key', 30, false, $partial, lang('Catalog.req_group')),
            'help_ar'   => $this->str($b, 'help_ar', 255, false, $partial, lang('Catalog.req_help')),
        ];
        foreach ($strs as $k => $v) {
            if ($v !== null || array_key_exists($k, $b)) {
                $out[$k] = $v;
            }
        }
        if (isset($out['group_key']) && !preg_match('/^[a-z][a-z0-9_]{0,29}$/', $out['group_key'])) {
            $this->errors['group_key'] = lang('Catalog.req_group_format');
        }
        foreach (['required', 'filterable', 'searchable', 'show_on_card', 'allow_other', 'is_active', 'is_private'] as $f) {
            $v = $this->flag($b, $f);
            if ($v !== null) {
                $out[$f] = $v;
            }
        }
        foreach (['sort' => [-100000, 100000], 'max_length' => [1, 5000]] as $k => [$lo, $hi]) {
            if (array_key_exists($k, $b)) {
                $out[$k] = $this->int($b, $k, $lo, $hi);
            }
        }
        foreach (['min_value', 'max_value'] as $k) {
            if (array_key_exists($k, $b)) {
                if ($b[$k] === null || $b[$k] === '') {
                    $out[$k] = null;
                } elseif (is_numeric($b[$k]) && !is_bool($b[$k])) {
                    $out[$k] = (float) $b[$k];
                } else {
                    $this->errors[$k] = lang('Catalog.req_number');
                }
            }
        }
        if (isset($out['min_value'], $out['max_value']) && $out['min_value'] > $out['max_value']) {
            $this->errors['max_value'] = lang('Catalog.req_minmax');
        }
        if (array_key_exists('visible_when', $b)) {
            $w = $b['visible_when'];
            if ($w === null) {
                $out['visible_when'] = null;
            } elseif (is_array($w) && is_string($w['field'] ?? null) && preg_match('/^[a-z][a-z0-9_]{1,39}$/', $w['field'])
                && is_array($w['in'] ?? null) && $w['in'] !== [] && count($w['in']) <= 50 && array_filter($w['in'], 'is_scalar') === $w['in']) {
                $out['visible_when'] = json_encode(['field' => $w['field'], 'in' => array_map('strval', array_values($w['in']))], JSON_UNESCAPED_UNICODE);
            } else {
                $this->errors['visible_when'] = lang('Catalog.req_visible_when');
            }
        }
        return $out;
    }
}
