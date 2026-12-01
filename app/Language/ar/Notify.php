<?php

// Customer notification texts that carry a variable (copy key notify.* in wex-web docs/copy/strings.ar.json).
return [
    'lockExtended'      => 'تم تمديد مدة تثبيت السعر حتى {time}.',
    'lockHoursInvalid'  => 'اختر مدة التمديد من الخيارات المتاحة.',
    'lockExtendedTitle' => 'تم تمديد تثبيت السعر',

    // Transfer rejected: the reason the customer is told (never the code).
    'transferRejected'  => 'تعذر قبول إشعار التحويل للطلب رقم {order_number}. السبب: {reason}',
    'rejectReason'      => [
        'unclear_receipt'   => 'صورة الإشعار غير واضحة، يرجى رفع صورة أوضح.',
        'amount_mismatch'   => 'المبلغ الظاهر في الإشعار لا يطابق مبلغ الطلب.',
        'wrong_account'     => 'التحويل لم يتم إلى الحساب المعتمد لدى المتجر.',
        'duplicate_receipt' => 'هذا الإشعار مكرر وقد سبق تقديمه.',
    ],
    'rejectReasonRequired' => 'اختر سبب رفض الإشعار.',
    'rejectTextRequired'   => 'اكتب سبب الرفض.',
    'rejectTextInvalid'    => 'نص السبب غير صالح.',
    'rejectTextTooLong'    => 'نص السبب يجب ألا يزيد على {max} حرفاً.',
    'reviewActionInvalid'  => 'اختر قبول الإشعار أو رفضه.',

    // Text the customer will read.
    'referenceCurrencyText' => 'لا تذكر العملة المرجعية أو سعر الصرف في نص يراه العميل.',

    // Staff notes on an order.
    'noteRequired'         => 'اكتب الملاحظة.',
    'noteTooLong'          => 'الملاحظة يجب ألا تزيد على {max} حرف.',
];
