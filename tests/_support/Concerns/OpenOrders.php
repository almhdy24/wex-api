<?php

declare(strict_types=1);

namespace Tests\Support\Concerns;

/** Test isolation: the shared testing DB keeps unpaid orders between classes; close them so the open-order cap never trips. */
final class OpenOrders
{
    public static function close(): void
    {
        \Config\Database::connect()->table('orders')->whereIn('status', ['pending_payment', 'payment_review'])->update(['status' => 'cancelled']);
    }
}
