<?php

namespace App\Libraries;

/**
 * Maps an order event to a staff-facing activity line. Pure: no database, no framework.
 * Returns null for events staff do not need to be told about.
 */
final class StaffActivity
{
    /** @return array{kind:string,title:string,body:string}|null */
    public static function describe(string $eventType, ?string $toStatus, string $orderNumber): ?array
    {
        if ($eventType === 'order_created') {
            return ['kind' => 'order', 'title' => 'طلب جديد', 'body' => "وصل الطلب رقم {$orderNumber}."];
        }
        if ($eventType === 'status_changed' && $toStatus === 'payment_review') {
            return ['kind' => 'payment', 'title' => 'إشعار تحويل جديد', 'body' => "الطلب رقم {$orderNumber} بانتظار المراجعة."];
        }
        if ($eventType === 'order_expired') {
            return ['kind' => 'order', 'title' => 'انتهت مهلة طلب', 'body' => "انتهت مهلة تثبيت السعر للطلب رقم {$orderNumber}."];
        }

        return null;
    }
}
