<?php

declare(strict_types=1);

namespace App\Enums;

/** Why a coupon cannot be applied. Unknown and inactive share one message so codes cannot be enumerated. */
enum CouponRejection: string
{
    case NotFound   = 'not_found';
    case Inactive   = 'inactive';
    case NotStarted = 'not_started';
    case Expired    = 'expired';
    case MinTotal   = 'min_total';
    case Exhausted  = 'exhausted';
    case UserLimit  = 'user_limit';

    public function messageKey(): string
    {
        return match ($this) {
            self::NotFound, self::Inactive => 'Store.coupon_invalid',
            self::NotStarted => 'Store.coupon_not_started',
            self::Expired    => 'Store.coupon_expired',
            self::MinTotal   => 'Store.coupon_min_total',
            self::Exhausted  => 'Store.coupon_exhausted',
            self::UserLimit  => 'Store.coupon_user_limit',
        };
    }
}
