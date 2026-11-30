<?php

declare(strict_types=1);

namespace App\Enums;

/** What an admin/staff CSV export contained. Value = the request `entity`. */
enum ExportEntity: string
{
    case Orders   = 'orders';
    case Products = 'products';

    public function action(): string
    {
        return $this->value . '_exported';
    }

    /** audit_logs.entity of the entry (singular, as for every other audit entry). */
    public function auditEntity(): string
    {
        return match ($this) {
            self::Orders   => 'order',
            self::Products => 'product',
        };
    }
}
