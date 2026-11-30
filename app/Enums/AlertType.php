<?php

declare(strict_types=1);

namespace App\Enums;

/** Customer product alert kinds (product_alerts.type). */
enum AlertType: string
{
    case BackInStock = 'back_in_stock';
    case PriceDrop   = 'price_drop';

    /** Notification type used with NotificationService / PushTemplates. */
    public function notificationType(): string
    {
        return match ($this) {
            self::BackInStock => 'back_in_stock',
            self::PriceDrop   => 'price_alert',
        };
    }
}
