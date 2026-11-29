<?php

declare(strict_types=1);

namespace App\Validation\Spec;

/** POST /admin/spec-fields/{id}/options (inline custom) and PUT/PATCH /admin/spec-options/{id}. */
final class SpecOptionRequest extends SpecRequest
{
    protected function rules(array $b, bool $partial): array
    {
        $out = [];
        if ($partial && array_key_exists('value', $b)) {
            $this->errors['value'] = 'لا يمكن تغيير قيمة الخيار بعد إنشائه (غيّر الاسم المعروض فقط)';
        }
        $label = $this->str($b, 'label_ar', 60, true, $partial, 'اسم الخيار مطلوب (حتى 60 حرفاً)');
        if ($label !== null) {
            $out['label_ar'] = $label;
        }
        if (!$partial && array_key_exists('label', $b) && !array_key_exists('label_ar', $b)) {
            // inline add accepts `label` as an alias
            $alias = $this->str($b, 'label', 60, true, false, 'اسم الخيار مطلوب (حتى 60 حرفاً)');
            unset($this->errors['label_ar']);
            if ($alias !== null) {
                $out['label_ar'] = $alias;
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
