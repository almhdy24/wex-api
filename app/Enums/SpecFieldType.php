<?php

declare(strict_types=1);

namespace App\Enums;

/** Field types of the spec schema engine (spec_fields.type). */
enum SpecFieldType: string
{
    case Text        = 'text';
    case Textarea    = 'textarea';
    case Number      = 'number';
    case Select      = 'select';
    case Multiselect = 'multiselect';
    case Boolean     = 'boolean';
    case Range       = 'range';

    /** Input name used by the v1 clients (legacy SpecSchema vocabulary). */
    public function legacyInput(int $optionCount = 0): string
    {
        return match ($this) {
            self::Text, self::Textarea => 'text',
            self::Number               => 'number',
            self::Range                => 'range',
            self::Select               => $optionCount > 0 && $optionCount <= 6 ? 'segmented' : 'select',
            self::Multiselect          => 'multi',
            self::Boolean              => 'boolean',
        };
    }

    public function hasOptions(): bool
    {
        return $this === self::Select || $this === self::Multiselect;
    }

    /** @return string[] */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
