<?php

declare(strict_types=1);

namespace App\Enums;

enum CouponType: string
{
    case Percent = 'percent';
    case Fixed   = 'fixed';

    /** Discount in whole SDG for a base amount (the payable amount after the app discount). Never takes the base to 0. */
    public function discount(int $value, int $baseSdg): int
    {
        if ($baseSdg <= 1 || $value <= 0) {
            return 0;
        }
        $raw = match ($this) {
            self::Percent => intdiv($baseSdg * min($value, 100), 100),
            self::Fixed   => $value,
        };

        return max(0, min($raw, $baseSdg - 1));
    }
}
