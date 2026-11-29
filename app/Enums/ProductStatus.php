<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Product lifecycle. Derived from the existing columns (is_draft, is_active) so nothing is
 * duplicated: draft = is_draft; archived = not draft and not active; published = active.
 */
enum ProductStatus: string
{
    case Draft     = 'draft';
    case Published = 'published';
    case Archived  = 'archived';

    public static function fromFlags(bool $isDraft, bool $isActive): self
    {
        return $isDraft ? self::Draft : ($isActive ? self::Published : self::Archived);
    }

    /** @return array{is_draft:int,is_active:int} */
    public function flags(): array
    {
        return match ($this) {
            self::Draft     => ['is_draft' => 1, 'is_active' => 0],
            self::Published => ['is_draft' => 0, 'is_active' => 1],
            self::Archived  => ['is_draft' => 0, 'is_active' => 0],
        };
    }

    /** @return string[] */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
