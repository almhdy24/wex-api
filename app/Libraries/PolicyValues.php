<?php

declare(strict_types=1);

namespace App\Libraries;

/** The 13 owner policy values: keys and the owner-confirmed defaults (mirror of wex-web src/content/policies/values.json). */
final class PolicyValues
{
    public const KEYS = [
        'legal_entity', 'contact_email', 'effective_date', 'grace_days', 'retention_days', 'hosting_country',
        'return_window', 'refund_method', 'delivery_time', 'failed_delivery', 'governing_law', 'liability', 'suspension_terms',
    ];

    public const MAX_LEN = 1000;

    /** @return array<string,string|array{ar:string,en:string}> every key present; unconfirmed values are '' */
    public static function defaults(): array
    {
        return [
            'legal_entity'     => ['ar' => 'ويكس تكنولوجي', 'en' => 'Wex Technology'],
            'contact_email'    => 'support@wex-technology.com',
            'effective_date'   => '',
            'grace_days'       => '14',
            'retention_days'   => '1825',
            'hosting_country'  => '',
            'return_window'    => [
                'ar' => 'لا يوجد إرجاع بعد الاستلام. يعاين العميل الجهاز عند الاستلام، فإذا ظهر فيه عيب تقني واضح يمنع الاستخدام العادي ولم يُذكر في صفحة الجهاز، يُرد إليه المبلغ المدفوع فورًا. وفي غير هذه الحالة لا يُقبل الإرجاع ولا الاسترداد بعد الاستلام.',
                'en' => 'There are no returns after receipt. The customer inspects the device on receipt. If it has a clear technical defect that prevents normal use and was not stated on the device page, the amount paid is refunded immediately. In any other case, returns and refunds are not accepted after receipt.',
            ],
            'refund_method'    => [
                'ar' => 'يُرد المبلغ المدفوع كاملًا، بالتحويل إلى الحساب الذي حوّل منه العميل.',
                'en' => 'The full amount paid is refunded by transfer to the account the customer paid from.',
            ],
            'delivery_time'    => '',
            'failed_delivery'  => '',
            'governing_law'    => [
                'ar' => 'قوانين جمهورية السودان، والمحاكم المختصة في ولاية الخرطوم.',
                'en' => 'the laws of the Republic of the Sudan, with the competent courts in Khartoum State.',
            ],
            'liability'        => [
                'ar' => 'لا تتجاوز مسؤولية المتجر قيمة الطلب المعني، ولا يتحمل المتجر الأضرار غير المباشرة.',
                'en' => "The store's liability does not exceed the value of the order concerned, and the store is not liable for indirect damages.",
            ],
            'suspension_terms' => [
                'ar' => 'يجوز للمتجر إيقاف الحساب عند تقديم بيانات كاذبة أو إشعارات تحويل مزوّرة أو إساءة استخدام التطبيق.',
                'en' => 'The store may suspend an account for false data, forged transfer receipts or misuse of the app.',
            ],
        ];
    }
}
