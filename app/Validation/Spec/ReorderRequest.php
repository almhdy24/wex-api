<?php

declare(strict_types=1);

namespace App\Validation\Spec;

/** POST .../reorder with {"ids":[3,1,2]} (new order, first = top). */
final class ReorderRequest extends SpecRequest
{
    protected function rules(array $b, bool $partial): array
    {
        $ids = $b['ids'] ?? null;
        if (!is_array($ids) || $ids === [] || count($ids) > 500 || !array_is_list($ids)) {
            $this->errors['ids'] = 'أرسل قائمة المعرّفات بالترتيب الجديد';
            return [];
        }
        $clean = [];
        foreach ($ids as $id) {
            $v = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($v === false) {
                $this->errors['ids'] = 'معرّف غير صالح في القائمة';
                return [];
            }
            $clean[] = $v;
        }
        if (count(array_unique($clean)) !== count($clean)) {
            $this->errors['ids'] = 'معرّفات مكررة';
            return [];
        }
        return ['ids' => $clean];
    }
}
