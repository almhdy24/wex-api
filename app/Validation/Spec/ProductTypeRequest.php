<?php

declare(strict_types=1);

namespace App\Validation\Spec;

/** POST/PUT/PATCH /admin/product-types */
final class ProductTypeRequest extends SpecRequest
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
            $out['key'] = $this->key($b, 'key', false);
        }
        foreach (['label_ar' => $this->str($b, 'label_ar', 80, true, $partial, lang('Catalog.req_type_label')),
                  'icon' => $this->str($b, 'icon', 40, false, $partial, lang('Catalog.req_icon'))] as $k => $v) {
            if ($v !== null || array_key_exists($k, $b)) {
                $out[$k] = $v;
            }
        }
        foreach (['sort' => $this->int($b, 'sort', -100000, 100000), 'is_active' => $this->flag($b, 'is_active')] as $k => $v) {
            if ($v !== null) {
                $out[$k] = $v;
            }
        }
        return $out;
    }
}
