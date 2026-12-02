<?php

namespace Config;

/**
 * Centralized Modern Standard Arabic (Fusha) push & notification templates.
 * Never includes sensitive data (bank account numbers, phone numbers, receipt images, AED/rates, or admin names).
 */
class PushTemplates
{
    public const CATEGORY_MAP = [
        'order_created'          => 'order_updates',
        'order_confirmed'        => 'order_updates',
        'order_ready_pickup'     => 'order_updates',
        'order_out_delivery'     => 'order_updates',
        'order_completed'        => 'order_updates',
        'order_cancelled'        => 'order_updates',
        'order_expired'          => 'order_updates',
        'price_lock_expiring'    => 'price_lock',
        'price_lock_extended'    => 'price_lock',
        'payment_proof_uploaded' => 'payment_updates',
        'payment_approved'       => 'payment_updates',
        'payment_rejected'       => 'payment_updates',
        'announcement'           => 'announcements',
        'price_alert'            => 'price_alerts',
        'back_in_stock'          => 'price_alerts',
        'admin_new_order'        => 'new_orders',
        'admin_receipt_uploaded' => 'receipts',
        'admin_payment_reminder' => 'receipts',
        'admin_low_stock'        => 'low_stock',
        'test'                   => 'order_updates',
    ];

    /** Notification-centre filter => preference categories it shows (the filters are derived from CATEGORY_MAP). */
    public const CENTRE_GROUPS = [
        'orders' => ['order_updates', 'price_lock', 'payment_updates'],
        'promos' => ['announcements', 'price_alerts'],
    ];

    /**
     * Customer types per centre filter, derived from CATEGORY_MAP so a new type can never be missing.
     * Admin-only types and the diagnostic `test` type never appear.
     *
     * @return array<string,list<string>>
     */
    public static function centreGroups(): array
    {
        $out = [];
        foreach (self::CENTRE_GROUPS as $group => $categories) {
            $out[$group] = [];
            foreach (self::CATEGORY_MAP as $type => $category) {
                if (!self::isAdminOnly($type) && $type !== 'test' && in_array($category, $categories, true)) {
                    $out[$group][] = $type;
                }
            }
        }

        return $out;
    }

    public const CRITICAL_TYPES = [
        'order_created',
        'payment_approved',
        'payment_rejected',
        'order_ready_pickup',
        'order_out_delivery',
        'price_lock_expiring',
        'price_lock_extended',
        'admin_new_order',
        'admin_receipt_uploaded',
        'admin_payment_reminder',
    ];

    /** Events meant for shop staff only: never an in-app row or a push for a customer account or a guest device. */
    public static function isAdminOnly(string $type): bool
    {
        return str_starts_with($type, 'admin_');
    }

    public static function getCategory(string $type): string
    {
        return self::CATEGORY_MAP[$type] ?? 'order_updates';
    }

    public static function isCritical(string $type): bool
    {
        return in_array($type, self::CRITICAL_TYPES, true);
    }

    public static function render(string $type, array $vars = []): array
    {
        $orderNumber = (string) ($vars['order_number'] ?? '');
        $minutes     = (int) ($vars['minutes'] ?? 0);
        $productName = (string) ($vars['product_name'] ?? '');

        return match ($type) {
            'order_created' => [
                'title' => 'تم استلام طلبك بنجاح',
                'body'  => "تم إنشاء طلبك رقم {$orderNumber} وتثبيت السعر. ارفع إشعار التحويل لإتمام الطلب.",
            ],
            'payment_proof_uploaded' => [
                'title' => 'تم استلام إشعار التحويل',
                'body'  => "طلبك رقم {$orderNumber} قيد المراجعة.",
            ],
            'payment_approved' => [
                'title' => 'تم تأكيد الدفع بنجاح',
                'body'  => "تم تأكيد الدفع لطلبك رقم {$orderNumber} وجارٍ تجهيزه.",
            ],
            'payment_rejected' => [
                'title' => 'تعذر تأكيد إشعار التحويل',
                'body'  => "تعذر قبول إشعار التحويل للطلب رقم {$orderNumber}. افتح الطلب وارفع إشعاراً صحيحاً.",
            ],
            'order_confirmed' => [
                'title' => 'تم تأكيد طلبك',
                'body'  => "تم تأكيد طلبك رقم {$orderNumber}، وجارٍ تجهيزه.",
            ],
            'order_ready_pickup' => [
                'title' => 'طلبك جاهز للاستلام',
                'body'  => "طلبك رقم {$orderNumber} جاهز للاستلام من المحل.",
            ],
            'order_out_delivery' => [
                'title' => 'طلبك خرج للتوصيل',
                'body'  => "طلبك رقم {$orderNumber} خرج للتوصيل.",
            ],
            'order_completed' => [
                'title' => 'تم تسليم طلبك',
                'body'  => "تم تسليم طلبك رقم {$orderNumber} بنجاح. شكراً لثقتك في ويكس تكنولوجي.",
            ],
            'order_cancelled' => [
                'title' => 'تم إلغاء الطلب',
                'body'  => "تم إلغاء طلبك رقم {$orderNumber}.",
            ],
            'price_lock_expiring' => [
                'title' => 'يقترب انتهاء تثبيت السعر',
                'body'  => "ينتهي تثبيت السعر للطلب رقم {$orderNumber} قريباً. ارفع إشعار التحويل قبل انتهاء المهلة.",
            ],
            'price_lock_extended' => [
                'title' => lang('Notify.lockExtendedTitle'),
                'body'  => lang('Notify.lockExtended', ['time' => (string) ($vars['time'] ?? '')]),
            ],
            'order_expired' => [
                'title' => 'انتهى تثبيت السعر للطلب',
                'body'  => "انتهت مهلة تثبيت السعر للطلب رقم {$orderNumber}، وأصبح الطلب منتهي الصلاحية.",
            ],
            'admin_new_order' => [
                'title' => 'طلب جديد',
                'body'  => "تم استلام طلب جديد رقم {$orderNumber}.",
            ],
            'admin_receipt_uploaded' => [
                'title' => 'إشعار تحويل جديد',
                'body'  => "تم رفع إشعار تحويل بنكي للطلب رقم {$orderNumber}.",
            ],
            'admin_payment_reminder' => [
                'title' => 'تذكير بمراجعة الدفع',
                'body'  => "الطلب رقم {$orderNumber} قيد المراجعة منذ مدة طويلة. راجع إشعار التحويل.",
            ],
            'admin_low_stock' => [
                'title' => 'انخفاض المخزون',
                'body'  => "المنتج {$productName} وصل إلى حد المخزون المنخفض.",
            ],
            'back_in_stock' => [
                'title' => 'عاد التوفر',
                'body'  => "{$productName} متوفر الآن. اطلبه قبل نفاد الكمية.",
            ],
            'price_alert' => [
                'title' => 'انخفض السعر',
                'body'  => "انخفض سعر {$productName} إلى " . (string) ($vars['price_sdg'] ?? '') . ' ج.س.',
            ],
            'test' => [
                'title' => 'إشعار تجريبي من ويكس',
                'body'  => 'تم تفعيل الإشعارات بنجاح على هذا الجهاز.',
            ],
            default => [
                'title' => (string) ($vars['title'] ?? 'إشعار من ويكس'),
                'body'  => (string) ($vars['body'] ?? ''),
            ],
        };
    }
}
