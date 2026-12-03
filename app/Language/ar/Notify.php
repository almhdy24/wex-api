<?php

// Customer notification texts that carry a variable (copy key notify.* in wex-web docs/copy/strings.ar.json).
return [
    'lockExtended'      => 'مُدّدت مدة تثبيت السعر حتى {time}.',
    'lockHoursInvalid'  => 'اختر مدة التمديد من الخيارات المتاحة.',
    'lockExtendedTitle' => 'مُدّد تثبيت السعر',

    // Transfer rejected: the reason the customer is told (never the code).
    'transferRejected'  => 'تعذّر قبول إشعار التحويل للطلب رقم {order_number}. السبب: {reason}',
    'rejectReason'      => [
        'unclear_receipt'   => 'صورة الإشعار غير واضحة. ارفع صورة أوضح.',
        'amount_mismatch'   => 'المبلغ الظاهر في الإشعار لا يطابق مبلغ الطلب.',
        'wrong_account'     => 'التحويل لم يتم إلى حساب المتجر المذكور في صفحة الطلب.',
        'duplicate_receipt' => 'هذا الإشعار مكرر وقد سبق تقديمه.',
    ],
    'rejectReasonRequired' => 'اختر سبب رفض الإشعار.',
    'rejectTextRequired'   => 'اكتب سبب الرفض.',
    'rejectTextInvalid'    => 'نص السبب غير صالح.',
    'rejectTextTooLong'    => 'نص السبب يجب ألا يزيد على {max} حرفًا.',
    'reviewActionInvalid'  => 'اختر قبول الإشعار أو رفضه.',

    // Text the customer will read.
    'referenceCurrencyText' => 'اكتب هذا النص دون ذكر عملة أخرى أو سعر صرف.',

    // Staff notes on an order.
    'noteRequired'         => 'اكتب الملاحظة.',
    'noteTooLong'          => 'الملاحظة يجب ألا تزيد على {max} حرف.',
];
