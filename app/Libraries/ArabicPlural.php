<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Arabic count phrases (same table as wex-web docs/copy/plural_table.json for "ساعة"):
 * 1 -> ساعة واحدة, 2 -> ساعتان, 3..10 -> N ساعات, 11..99 -> N ساعةً, 100+ -> N ساعة.
 * Digits stay Western so the text is identical on every client.
 */
final class ArabicPlural
{
    public static function hours(int $n): string
    {
        return match (true) {
            $n <= 0   => 'لا ساعات',
            $n === 1  => 'ساعة واحدة',
            $n === 2  => 'ساعتان',
            $n <= 10  => $n . ' ساعات',
            $n <= 99  => $n . ' ساعةً',
            default   => $n . ' ساعة',
        };
    }
}
