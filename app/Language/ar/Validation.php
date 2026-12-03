<?php

declare(strict_types=1);

/**
 * Arabic Translation for CodeIgniter 4 Validation Rules
 * Wex Technology API
 */
return [
    // Core Messages
    'noRuleSets'            => 'لم تُحدَّد مجموعات قواعد للتحقق.',
    'ruleNotFound'          => 'القاعدة "{0}" غير صالحة.',
    'groupNotFound'         => 'مجموعة القواعد "{0}" غير موجودة.',
    'groupNotArray'         => 'مجموعة القواعد "{0}" ليست مصفوفة.',
    'invalidTemplate'       => 'قالب التحقق "{0}" غير صالح.',

    // Rule Messages
    'alpha'                 => 'يقبل {field} الأحرف فقط.',
    'alpha_dash'            => 'يقبل {field} الأحرف والأرقام والشرطات فقط.',
    'alpha_numeric'         => 'يقبل {field} الأحرف والأرقام فقط.',
    'alpha_numeric_punct'   => 'يقبل {field} الأحرف والأرقام والمسافات وعلامات الترقيم المسموحة فقط.',
    'alpha_numeric_space'   => 'يقبل {field} الأحرف والأرقام والمسافات فقط.',
    'alpha_space'           => 'يقبل {field} الأحرف والمسافات فقط.',
    'decimal'               => 'أدخل في {field} عددًا عشريًا.',
    'differs'               => 'يجب أن تختلف قيمة {field} عن {param}.',
    'equals'                => 'يجب أن تساوي قيمة {field} القيمة: {param}.',
    'exact_length'          => 'يجب أن يساوي طول {field} {param} من الأحرف.',
    'field_exists'          => 'الحقل {field} غير موجود.',
    'greater_than'          => 'يجب أن تزيد قيمة {field} على {param}.',
    'greater_than_equal_to' => 'يجب ألا تقل قيمة {field} عن {param}.',
    'hex'                   => 'يقبل {field} الأرقام والأحرف من a إلى f فقط.',
    'in_list'               => 'اختر لـ {field} قيمة من القائمة: {param}.',
    'integer'               => 'أدخل في {field} عددًا صحيحًا.',
    'is_natural'            => 'أدخل في {field} أرقامًا فقط.',
    'is_natural_no_zero'    => 'أدخل في {field} عددًا أكبر من الصفر.',
    'is_not_unique'         => 'قيمة {field} غير موجودة.',
    'is_unique'             => 'قيمة {field} مستخدمة من قبل.',
    'less_than'             => 'يجب أن تقل قيمة {field} عن {param}.',
    'less_than_equal_to'    => 'يجب ألا تزيد قيمة {field} على {param}.',
    'matches'               => 'قيمة {field} لا تطابق {param}.',
    'max_length'            => 'لا يزيد طول {field} على {param} من الأحرف.',
    'min_length'            => 'لا يقل طول {field} عن {param} من الأحرف.',
    'not_equals'            => 'لا يمكن أن تكون قيمة {field}: {param}.',
    'not_in_list'           => 'لا يمكن أن تكون قيمة {field} إحدى القيم: {param}.',
    'numeric'               => 'أدخل في {field} أرقامًا فقط.',
    'regex_match'           => 'صيغة {field} غير صحيحة.',
    'required'              => 'حقل {field} مطلوب.',
    'required_with'         => '{field} مطلوب عند وجود {param}.',
    'required_without'      => '{field} مطلوب عند غياب {param}.',
    'string'                => 'أدخل في {field} نصًا صالحًا.',
    'timezone'              => 'المنطقة الزمنية في {field} غير صالحة.',
    'valid_base64'          => 'نص base64 في {field} غير صالح.',
    'valid_email'           => 'أدخل في {field} بريدًا إلكترونيًا صالحًا.',
    'valid_emails'          => 'أدخل في {field} عناوين بريد إلكتروني صالحة.',
    'valid_ip'              => 'عنوان IP في {field} غير صالح.',
    'valid_url'             => 'الرابط في {field} غير صالح.',
    'valid_url_strict'      => 'الرابط في {field} غير صالح.',
    'valid_date'            => 'التاريخ في {field} غير صالح.',
    'valid_json'            => 'نص JSON في {field} غير صالح.',

    // Credit Cards
    'valid_cc_number'       => 'رقم البطاقة في {field} غير صالح.',

    // Files
    'uploaded'              => 'تعذّر رفع الملف. اختر ملفًا آخر.',
    'max_size'              => 'حجم الملف في {field} أكبر من المسموح.',
    'is_image'              => 'الملف في {field} ليس صورة صالحة.',
    'mime_in'               => 'نوع الملف في {field} غير مسموح.',
    'ext_in'                => 'امتداد الملف في {field} غير مسموح.',
    'max_dims'              => 'أبعاد الصورة في {field} أكبر من المسموح.',
    'min_dims'              => 'أبعاد الصورة في {field} أصغر من المطلوب.',
];
