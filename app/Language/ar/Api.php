<?php

return [
    // General & System
    'ping_success'             => 'خدمة ويكس تكنولوجي تعمل.',
    'not_found'                => 'العنصر المطلوب غير موجود. عد إلى الصفحة السابقة وحاول مرة أخرى.',
    'route_not_found'          => 'الرابط المطلوب غير موجود. عد إلى الصفحة الرئيسية للمتجر.',
    'unauthorized'             => 'انتهت جلسة الدخول أو لم تبدأ. سجّل الدخول وحاول مرة أخرى.',
    'forbidden'                => 'ليس لديك صلاحية لهذا الإجراء. سجّل الدخول بحساب مخوّل أو تواصل مع إدارة المتجر.',
    'validation_failed'        => 'بعض البيانات غير صحيحة. صحّح الحقول المحددة وحاول مرة أخرى.',
    'conflict'                 => 'تعذّر إتمام العملية بسبب تعارض في البيانات. حدّث الصفحة وحاول مرة أخرى.',
    'too_many_requests'        => 'عدد الطلبات كبير. انتظر قليلًا ثم حاول مرة أخرى.',
    'method_not_allowed'       => 'هذا الإجراء غير مدعوم. حدّث الصفحة وحاول مرة أخرى.',
    'unsupported_media'        => 'نوع البيانات المرسلة غير مدعوم. أعد المحاولة من الصفحة نفسها.',
    'body_too_large'           => 'حجم البيانات المرسلة أكبر من المسموح. صغّر الحجم وحاول مرة أخرى.',
    'body_not_object'          => 'صيغة البيانات غير صحيحة. حدّث الصفحة وحاول مرة أخرى.',
    'body_invalid_json'        => 'تعذّر قراءة البيانات المرسلة. حدّث الصفحة وحاول مرة أخرى.',
    'server_error'             => 'حدث خطأ غير متوقع. حاول مرة أخرى بعد قليل.',
    'schema_outdated_admin'    => 'قاعدة البيانات تحتاج إلى تحديث. شغّل ترحيلات قاعدة البيانات ثم أعد المحاولة، وأرفق رمز المرجع عند التبليغ.',
    'bad_request'              => 'تعذّر فهم الطلب. تحقق من البيانات وحاول مرة أخرى.',
    'payload_too_large'        => 'حجم البيانات المرسلة أكبر من المسموح. صغّر الحجم وحاول مرة أخرى.',
    'schema_outdated'          => 'حدث خطأ غير متوقع. حاول مرة أخرى بعد قليل، وإن استمر تواصل مع إدارة المتجر.',

    // Authentication
    'server_busy'              => 'الخادم مشغول حالياً. حاول مرة أخرى بعد قليل.',
    'maintenance'              => 'الخادم في صيانة قصيرة. جارٍ إعادة المحاولة تلقائيًا.',
    'mail_unavailable'         => 'تعذّر إرسال رمز التحقق الآن. حاول مرة أخرى بعد قليل.',
    'otp_sent'                 => 'أُرسل رمز التحقق إلى بريدك الإلكتروني.',
    'otp_invalid'              => 'الرمز غير صحيح أو منتهي الصلاحية.',
    'otp_max_attempts'         => 'تجاوزت عدد المحاولات المسموح. اطلب رمزًا جديدًا.',
    'otp_cooldown'             => 'انتظر قليلًا قبل طلب رمز جديد.',
    'name_required_new_user'   => 'أدخل اسمك لإكمال التسجيل.',
    'google_auth_failed'       => 'تعذّر التحقق من حساب Google.',
    'account_inactive'         => 'حسابك معطّل مؤقتًا. تواصل مع إدارة المتجر.',
    'refresh_token_invalid'    => 'انتهت جلسة الدخول. سجّل الدخول من جديد.',
    'logged_out'               => 'سُجّل خروجك.',
    'logged_out_all'           => 'أُنهيت جميع الجلسات.',
    'profile_updated'          => 'حُدّثت البيانات.',
    'preferences_updated'      => 'حُفظت تفضيلات الإشعارات.',
    'account_deleted'          => 'أُغلق الحساب.',
    'invalid_phone'            => 'رقم الهاتف غير صالح. أدخل رقمًا سودانيًا يبدأ بـ 09 أو 01.',

    // Products & Catalog
    'product_not_found'        => 'الجهاز غير موجود أو موقوف.',
    'product_created'          => 'أُضيف الجهاز.',
    'product_updated'          => 'حُدّث الجهاز.',
    'product_deleted'          => 'حُذف الجهاز.',
    'image_uploaded'           => 'رُفعت الصور.',
    'image_deleted'            => 'حُذفت الصورة.',
    'image_primary_set'        => 'عُيّنت الصورة الرئيسية.',
    'category_created'         => 'أُضيفت الفئة.',
    'category_updated'         => 'حُدّثت الفئة.',
    'category_deleted'         => 'حُذفت الفئة.',
    'brand_created'            => 'أُضيفت الماركة.',
    'brand_updated'            => 'حُدّثت الماركة.',
    'brand_deleted'            => 'حُذفت الماركة.',

    // Orders & Price Lock
    'order_created'            => 'أُنشئ الطلب. حوّل المبلغ ثم ارفع إشعار التحويل.',
    'order_not_found'          => 'الطلب غير موجود.',
    'stock_insufficient'       => 'لا يوجد مخزون كافٍ لهذا الجهاز.',
    'order_cancelled'          => 'أُلغي الطلب.',
    'order_cannot_cancel'      => 'لا يمكن إلغاء الطلب في هذه المرحلة.',
    'lock_expired'             => 'انتهت مهلة تثبيت السعر لهذا الطلب.',
    'lock_extended'            => 'مُدّدت مهلة تثبيت السعر.',
    'reorder_success'          => 'أُنشئ طلب جديد بالأسعار الحالية.',
    'status_transition_denied' => 'لا يمكن نقل الطلب من حالته الحالية إلى الحالة المطلوبة.',
    'status_updated'           => 'حُدّثت حالة الطلب.',

    // Payment Proofs
    'proof_uploaded'           => 'استُلم إشعار التحويل وهو قيد المراجعة.',
    'proof_not_allowed'        => 'لا يمكن رفع إشعار تحويل في حالة الطلب الحالية.',
    'proof_approved'           => 'أُكّد الدفع واعتُمد الطلب.',
    'proof_rejected'           => 'رُفض إشعار التحويل.',
    'proof_reject_note_req'    => 'اكتب سبب الرفض ليعرفه العميل.',
    'proof_not_found'          => 'إشعار التحويل غير موجود.',

    // Settings & Rates
    'settings_updated'         => 'حُدّثت الإعدادات.',
    'rate_updated'             => 'حُدّث سعر الصرف.',
    'shipping_zone_saved'      => 'حُفظت منطقة التوصيل.',
    'shipping_zone_deleted'    => 'حُذفت منطقة التوصيل.',

    // Admin & Users
    'user_not_found'           => 'المستخدم غير موجود.',
    'user_updated'             => 'حُدّثت بيانات المستخدم.',
    'role_updated'             => 'غُيّر دور المستخدم.',
    'user_deactivated'         => 'عُطّل الحساب.',
    'user_activated'           => 'فُعّل الحساب.',
    'admin_created'            => 'عُيّن المستخدم مسؤولًا.',

    // Notifications
    'notification_read'        => 'عُلّم الإشعار كمقروء.',
    'all_notifications_read'   => 'عُلّمت جميع الإشعارات كمقروءة.',

    // Payment Accounts
    'payment_account_created'   => 'أُضيف حساب الدفع.',
    'payment_account_updated'   => 'حُدّث حساب الدفع.',
    'payment_account_deleted'   => 'حُذف حساب الدفع.',
    'payment_account_toggled'   => 'تغيّرت حالة حساب الدفع.',
    'payment_accounts_reordered'=> 'حُدّث ترتيب حسابات الدفع.',

    // Announcements
    'announcement_created'     => 'أُنشئ شريط الإعلان.',
    'announcement_updated'     => 'حُدّث شريط الإعلان.',
    'announcement_deleted'     => 'حُذف شريط الإعلان.',
    'announcement_toggled'     => 'تغيّرت حالة شريط الإعلان.',

    // Content Management

    'home_section_created'     => 'أُنشئ قسم الصفحة الرئيسية.',
    'home_section_updated'     => 'حُدّث قسم الصفحة الرئيسية.',
    'home_section_deleted'     => 'حُذف قسم الصفحة الرئيسية.',
    'home_section_toggled'     => 'تغيّرت حالة قسم الصفحة الرئيسية.',
    'home_sections_reordered'  => 'حُدّث ترتيب أقسام الصفحة الرئيسية.',

    'faq_created'              => 'أُنشئ السؤال الشائع.',
    'faq_updated'              => 'حُدّث السؤال الشائع.',
    'faq_deleted'              => 'حُذف السؤال الشائع.',
    'faq_toggled'              => 'تغيّرت حالة السؤال الشائع.',
    'faq_reordered'            => 'حُدّث ترتيب الأسئلة الشائعة.',

    'page_created'             => 'أُنشئت الصفحة.',
    'page_updated'             => 'حُدّثت الصفحة.',
    'page_deleted'             => 'حُذفت الصفحة.',
    'page_toggled'             => 'تغيّرت حالة الصفحة.',

    // Recent Purchases
    'recent_purchase_hidden'   => 'حُدّثت حالة ظهور الطلب في شريط المشتريات.',
    'ticker_settings_updated'  => 'حُدّثت إعدادات شريط المشتريات.',
    'idempotency_key_reused' => 'مفتاح منع التكرار مستخدم من قبل مع طلب مختلف.',
];
