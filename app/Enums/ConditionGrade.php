<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Cosmetic/functional grade of a unit. The customer-facing explanation lives in ONE place:
 * app/Language/ar/Catalog.php (grade_*_label and grade_*_explain), exposed through GET /spec-schema meta.
 */
enum ConditionGrade: string
{
    case New = 'new';
    case A   = 'A';
    case B   = 'B';
    case C   = 'C';

    /** @return string[] */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }

    public function label(): string
    {
        return lang('Catalog.grade_' . $this->value . '_label');
    }

    public function explain(): string
    {
        return lang('Catalog.grade_' . $this->value . '_explain');
    }

    /** @return array<int,array{value:string,label:string,explain:string}> */
    public static function describe(): array
    {
        $out = [];
        foreach (self::cases() as $c) {
            $out[] = [
                'value'   => $c->value,
                'label'   => $c->label(),
                'explain' => $c->explain(),
            ];
        }
        return $out;
    }
}
