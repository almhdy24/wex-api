# Arabic copy review (wex-api)

Strings rewritten: 430 (lines changed; language files by key, other files by file:line).

Rules: simple modern Fusha, short active sentences, no "يرجى" or "تم ... بنجاح", no first-person plural, tanween as ـًا, تعذّر, final period, glossary (مسؤول not مدير), Western digits, ج.س after the number. Placeholders and keys unchanged. Legal policy page content in the database and migrations is untouched.

| key | old | new | reason |
|---|---|---|---|
| app/Commands/AdminCreate.php:56 | $name = 'مدير النظام'; | $name = 'مسؤول النظام'; | glossary: مسؤول |
| app/Commands/IntegrityRepair.php:65 | CLI::write('✅ تم تطبيق كافة الإصلاحات بنجاح.', 'green'); | CLI::write('✅ طُبّقت جميع الإصلاحات.', 'green'); | remove "بنجاح" filler, short passive form |
| app/Commands/PushFcmTest.php:39 | 'body'  => 'تم اختبار توصيل إشعارات FCM بنجاح.', | 'body'  => 'نجح اختبار إشعارات FCM.', | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Config/PushTemplates.php:98 | 'title' => 'تم استلام طلبك بنجاح', | 'title' => 'استُلم طلبك', | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Config/PushTemplates.php:99 | 'body'  => "تم إنشاء طلبك رقم {$orderNumber} وتثبيت السعر. ارفع إشعار التحويل لإتمام الطلب.", | 'body'  => "أُنشئ طلبك رقم {$orderNumber} وثُبّت السعر. ارفع إشعار التحويل لإتمام الطلب.", | wording |
| app/Config/PushTemplates.php:102 | 'title' => 'تم استلام إشعار التحويل', | 'title' => 'استُلم إشعار التحويل', | short passive instead of تم |
| app/Config/PushTemplates.php:106 | 'title' => 'تم تأكيد الدفع بنجاح', | 'title' => 'أُكّد الدفع', | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Config/PushTemplates.php:107 | 'body'  => "تم تأكيد الدفع لطلبك رقم {$orderNumber} وجارٍ تجهيزه.", | 'body'  => "أُكّد الدفع لطلبك رقم {$orderNumber}. جارٍ تجهيزه.", | wording |
| app/Config/PushTemplates.php:110 | 'title' => 'تعذر تأكيد إشعار التحويل', | 'title' => 'تعذّر تأكيد إشعار التحويل', | تعذّر |
| app/Config/PushTemplates.php:111 | 'body'  => "تعذر قبول إشعار التحويل للطلب رقم {$orderNumber}. افتح الطلب وارفع إشعاراً صحيحاً.", | 'body'  => "تعذّر قبول إشعار التحويل للطلب رقم {$orderNumber}. افتح الطلب وارفع إشعارًا صحيحًا.", | consistent tanween ـًا; تعذّر |
| app/Config/PushTemplates.php:114 | 'title' => 'تم تأكيد طلبك', | 'title' => 'أُكّد طلبك', | short passive instead of تم |
| app/Config/PushTemplates.php:115 | 'body'  => "تم تأكيد طلبك رقم {$orderNumber}، وجارٍ تجهيزه.", | 'body'  => "أُكّد طلبك رقم {$orderNumber}. جارٍ تجهيزه.", | wording |
| app/Config/PushTemplates.php:126 | 'title' => 'تم تسليم طلبك', | 'title' => 'سُلّم طلبك', | short passive instead of تم |
| app/Config/PushTemplates.php:127 | 'body'  => "تم تسليم طلبك رقم {$orderNumber} بنجاح. شكراً لثقتك في ويكس تكنولوجي.", | 'body'  => "سُلّم طلبك رقم {$orderNumber}. شكرًا لثقتك في ويكس تكنولوجي.", | remove "بنجاح" filler, short passive form; consistent tanween ـًا |
| app/Config/PushTemplates.php:130 | 'title' => 'تم إلغاء الطلب', | 'title' => 'أُلغي الطلب', | short passive instead of تم |
| app/Config/PushTemplates.php:131 | 'body'  => "تم إلغاء طلبك رقم {$orderNumber}.", | 'body'  => "أُلغي طلبك رقم {$orderNumber}.", | wording |
| app/Config/PushTemplates.php:135 | 'body'  => "ينتهي تثبيت السعر للطلب رقم {$orderNumber} قريباً. ارفع إشعار التحويل قبل انتهاء المهلة.", | 'body'  => "ينتهي تثبيت السعر للطلب رقم {$orderNumber} قريبًا. ارفع إشعار التحويل قبل انتهاء المهلة.", | consistent tanween ـًا |
| app/Config/PushTemplates.php:147 | 'body'  => "تم استلام طلب جديد رقم {$orderNumber}.", | 'body'  => "وصل طلب جديد رقم {$orderNumber}.", | wording |
| app/Config/PushTemplates.php:151 | 'body'  => "تم رفع إشعار تحويل بنكي للطلب رقم {$orderNumber}.", | 'body'  => "رُفع إشعار تحويل للطلب رقم {$orderNumber}.", | wording |
| app/Config/PushTemplates.php:171 | 'body'  => 'تم تفعيل الإشعارات بنجاح على هذا الجهاز.', | 'body'  => 'فُعّلت الإشعارات على هذا الجهاز.', | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/AnnouncementAdminController.php:42 | return $this->respondSuccess($item->toArray(), 'تم إنشاء الإعلان بنجاح.', 201); | return $this->respondSuccess($item->toArray(), 'أُنشئ الإعلان.', 201); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/AnnouncementAdminController.php:57 | return $this->respondSuccess($item->toArray(), 'تم تحديث الإعلان بنجاح.'); | return $this->respondSuccess($item->toArray(), 'حُدّث الإعلان.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/AnnouncementAdminController.php:69 | return $this->respondSuccess(null, 'تم حذف الإعلان بنجاح.'); | return $this->respondSuccess(null, 'حُذف الإعلان.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/CategoryAdminController.php:139 | throw new \App\Exceptions\ConflictException('لا يمكن حذف الفئة لوجود منتجات مرتبطة بها، انقل المنتجات إلى فئة أخرى أولاً.'); | throw new \App\Exceptions\ConflictException('لا يمكن حذف الفئة لوجود منتجات مرتبطة بها، انقل المنتجات إلى فئة أخرى أولًا.'); | consistent tanween ـًا |
| app/Controllers/Api/V1/Admin/FaqAdminController.php:42 | return $this->respondSuccess($faq->toArray(), 'تم إنشاء السؤال الشائع بنجاح.', 201); | return $this->respondSuccess($faq->toArray(), 'أُنشئ السؤال الشائع.', 201); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/FaqAdminController.php:57 | return $this->respondSuccess($faq->toArray(), 'تم تحديث السؤال الشائع بنجاح.'); | return $this->respondSuccess($faq->toArray(), 'حُدّث السؤال الشائع.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/FaqAdminController.php:69 | return $this->respondSuccess(null, 'تم حذف السؤال الشائع بنجاح.'); | return $this->respondSuccess(null, 'حُذف السؤال الشائع.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/HomeSectionAdminController.php:42 | return $this->respondSuccess($section->toArray(), 'تم إنشاء قسم الصفحة الرئيسية بنجاح.', 201); | return $this->respondSuccess($section->toArray(), 'أُنشئ قسم الصفحة الرئيسية.', 201); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/HomeSectionAdminController.php:57 | return $this->respondSuccess($section->toArray(), 'تم تحديث قسم الصفحة الرئيسية بنجاح.'); | return $this->respondSuccess($section->toArray(), 'حُدّث قسم الصفحة الرئيسية.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/HomeSectionAdminController.php:69 | return $this->respondSuccess(null, 'تم حذف قسم الصفحة الرئيسية بنجاح.'); | return $this->respondSuccess(null, 'حُذف قسم الصفحة الرئيسية.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/OrderAdminController.php:87 | return $this->respondSuccess($presented, 'تم تحديث حالة الطلب بنجاح'); | return $this->respondSuccess($presented, 'حُدّثت حالة الطلب.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/OrderAdminController.php:120 | return $this->respondSuccess($presented, 'تم تمديد فترة تثبيت السعر بنجاح'); | return $this->respondSuccess($presented, 'مُدّدت فترة تثبيت السعر.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/OrderAdminController.php:135 | return $this->respondSuccess(AdminOrderPresenter::present($updated), 'تم تمديد فترة تثبيت السعر بنجاح'); | return $this->respondSuccess(AdminOrderPresenter::present($updated), 'مُدّدت فترة تثبيت السعر.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/PageAdminController.php:43 | return $this->respondSuccess($page->toArray(), 'تم إنشاء الصفحة بنجاح.', 201); | return $this->respondSuccess($page->toArray(), 'أُنشئت الصفحة.', 201); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/PageAdminController.php:58 | return $this->respondSuccess($page->toArray(), 'تم تحديث الصفحة بنجاح.'); | return $this->respondSuccess($page->toArray(), 'حُدّثت الصفحة.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/PageAdminController.php:70 | return $this->respondSuccess(null, 'تم حذف الصفحة بنجاح.'); | return $this->respondSuccess(null, 'حُذفت الصفحة.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/PaymentAccountAdminController.php:23 | throw new ForbiddenException('إدارة حسابات الدفع متاحة للمدير فقط.'); | throw new ForbiddenException('إدارة حسابات الدفع متاحة للمسؤول فقط.'); | glossary: مسؤول |
| app/Controllers/Api/V1/Admin/PaymentAccountAdminController.php:54 | return $this->respondSuccess($account->toArray(), 'تمت إضافة حساب الدفع بنجاح.', 201); | return $this->respondSuccess($account->toArray(), 'أُضيف حساب الدفع.', 201); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/PaymentAccountAdminController.php:70 | return $this->respondSuccess($account->toArray(), 'تم تحديث بيانات حساب الدفع بنجاح.'); | return $this->respondSuccess($account->toArray(), 'حُدّث حساب الدفع.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/PaymentAccountAdminController.php:86 | return $this->respondSuccess(null, 'تم حذف حساب الدفع بنجاح.'); | return $this->respondSuccess(null, 'حُذف حساب الدفع.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/PaymentAdminController.php:49 | ? 'تم قبول إشعار التحويل البنكي وتأكيد الطلب بنجاح' | ? 'قُبل إشعار التحويل وأُكّد الطلب.' | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/PaymentAdminController.php:50 | : 'تم رفض إشعار التحويل البنكي وتحديث حالة الطلب'; | : 'رُفض إشعار التحويل وحُدّثت حالة الطلب.'; | short passive instead of تم |
| app/Controllers/Api/V1/Admin/ProductAdminController.php:146 | throw new ValidationFailedException(['stock_quantity' => 'الكمية مطلوبة ويجب أن تكون رقماً']); | throw new ValidationFailedException(['stock_quantity' => 'الكمية مطلوبة ويجب أن تكون رقمًا']); | consistent tanween ـًا |
| app/Controllers/Api/V1/Admin/ProductAdminController.php:156 | return $this->respondSuccess(AdminProductPresenter::present($product), 'تم تحديث كمية المخزون بنجاح'); | return $this->respondSuccess(AdminProductPresenter::present($product), 'حُدّثت كمية المخزون.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/ProductAdminController.php:173 | return $this->respondSuccess(null, 'تم ربط الإكسسوار بالجهاز بنجاح'); | return $this->respondSuccess(null, 'رُبط الإكسسوار بالجهاز.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/ProductAdminController.php:184 | return $this->respondSuccess(null, 'تم فك ارتباط الإكسسوار بنجاح'); | return $this->respondSuccess(null, 'فُكّ ارتباط الإكسسوار.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/ProductImageAdminController.php:54 | throw new ValidationFailedException(['images' => 'يرجى اختيار صورة واحدة على الأقل']); | throw new ValidationFailedException(['images' => 'اختر صورة واحدة على الأقل.']); | remove يرجى (direct imperative) |
| app/Controllers/Api/V1/Admin/ProductImageAdminController.php:152 | return $this->respondSuccess($images, 'تم تحديث ترتيب الصور بنجاح'); | return $this->respondSuccess($images, 'حُدّث ترتيب الصور.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/RateAdminController.php:54 | throw new ValidationFailedException('سعر الصرف مطلوب ويجب أن يكون رقماً صحيحاً.', [ | throw new ValidationFailedException('سعر الصرف مطلوب ويجب أن يكون رقمًا صحيحًا.', [ | consistent tanween ـًا |
| app/Controllers/Api/V1/Admin/RateAdminController.php:65 | return $this->respondSuccess($updated, 'تم تحديث سعر الصرف بنجاح'); | return $this->respondSuccess($updated, 'حُدّث سعر الصرف.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/SettingAdminController.php:46 | return $this->respondSuccess($updated, 'تم تحديث الإعدادات بنجاح'); | return $this->respondSuccess($updated, 'حُدّثت الإعدادات.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/ShippingZoneAdminController.php:71 | throw new ValidationFailedException('بيانات منطقة التوصيل غير صالحة أو الولاية مسجلة مسبقاً.', $this->validator->getErrors()); | throw new ValidationFailedException('بيانات منطقة التوصيل غير صالحة أو الولاية مسجلة مسبقًا.', $this->validator->getErrors()); | consistent tanween ـًا |
| app/Controllers/Api/V1/Admin/ShippingZoneAdminController.php:98 | ], 'تمت إضافة منطقة التوصيل بنجاح', ResponseInterface::HTTP_CREATED); | ], 'أُضيفت منطقة التوصيل.', ResponseInterface::HTTP_CREATED); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/ShippingZoneAdminController.php:155 | ], 'تم تحديث منطقة التوصيل بنجاح'); | ], 'حُدّثت منطقة التوصيل.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/ShippingZoneAdminController.php:182 | return $this->respondSuccess(null, 'تم حذف منطقة التوصيل بنجاح'); | return $this->respondSuccess(null, 'حُذفت منطقة التوصيل.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/SpecAdminController.php:147 | return $this->respondSuccess($r['option'], 'الخيار موجود مسبقاً'); | return $this->respondSuccess($r['option'], 'الخيار موجود مسبقًا'); | consistent tanween ـًا |
| app/Controllers/Api/V1/Admin/UserAdminController.php:184 | ], 'تم تحديث دور المستخدم بنجاح'); | ], 'حُدّث دور المستخدم.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/Admin/UserAdminController.php:230 | $msg = $newStatus ? 'تم تفعيل الحساب بنجاح' : 'تم تعطيل الحساب بنجاح'; | $msg = $newStatus ? 'فُعّل الحساب.' : 'عُطّل الحساب.'; | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/AuthController.php:46 | return $this->respondSuccess($this->filterAuthData($data), 'تم تسجيل الدخول بنجاح'); | return $this->respondSuccess($this->filterAuthData($data), 'سُجّل دخولك.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/AuthController.php:102 | return $this->respondSuccess($this->filterAuthData($data), 'تم تأكيد الرمز وتسجيل الدخول بنجاح'); | return $this->respondSuccess($this->filterAuthData($data), 'تأكّد الرمز وسُجّل دخولك.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/AuthController.php:148 | return $this->respondSuccess($data, 'تم تسجيل الدخول بنجاح لبيئة الاختبار'); | return $this->respondSuccess($data, 'سُجّل الدخول إلى بيئة الاختبار.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/AuthController.php:225 | return $this->respondSuccess($this->filterAuthData($data), 'تم تحديث جلسة الدخول بنجاح'); | return $this->respondSuccess($this->filterAuthData($data), 'حُدّثت جلسة الدخول.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/InternalController.php:56 | return $this->respondError('تم التثبيت مسبقاً. احذف INSTALL_TOKEN من ملف .env.', 410); | return $this->respondError('تم التثبيت مسبقًا. احذف INSTALL_TOKEN من ملف .env.', 410); | consistent tanween ـًا; short passive instead of تم |
| app/Controllers/Api/V1/InternalController.php:62 | (string) ($body['admin_name'] ?? 'مدير المتجر'), | (string) ($body['admin_name'] ?? 'مسؤول المتجر'), | glossary: مسؤول |
| app/Controllers/Api/V1/InternalController.php:66 | return $this->respondSuccess($result, 'تم التثبيت بنجاح. احذف INSTALL_TOKEN من ملف .env الآن.'); | return $this->respondSuccess($result, 'اكتمل التثبيت. احذف INSTALL_TOKEN من ملف .env الآن.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/MeController.php:145 | 'تم ربط حساب Google بنجاح' | 'رُبط حساب Google.' | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/MeController.php:171 | 'تم إلغاء ربط حساب Google بنجاح' | 'أُلغي ربط حساب Google.' | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/OrderController.php:48 | $res = $this->respondSuccess($presented, 'تم إنشاء الطلب بنجاح وتثبيت السعر', ResponseInterface::HTTP_CREATED); | $res = $this->respondSuccess($presented, 'أُنشئ الطلب وثُبّت السعر.', ResponseInterface::HTTP_CREATED); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/Api/V1/OrderController.php:102 | return $this->respondSuccess($presented, 'تم إلغاء الطلب بنجاح'); | return $this->respondSuccess($presented, 'أُلغي الطلب.'); | remove "بنجاح" filler, short passive form; short passive instead of تم |
| app/Controllers/InstallController.php:55 | $data['error'] = 'بريد المدير مطلوب ويجب أن يكون صحيحاً.'; | $data['error'] = 'بريد المسؤول مطلوب ويجب أن يكون صحيحًا.'; | glossary: مسؤول; consistent tanween ـًا |
| Account.setting_account_deletion_grace_days | مدة مهلة حذف الحساب بين %d و%d يوماً. | مدة مهلة حذف الحساب بين %d و%d يومًا. | consistent tanween ـًا |
| Account.setting_order_retention_days | مدة الاحتفاظ بسجلات الطلبات المجهّلة بين %d و%d يوماً. | مدة الاحتفاظ بسجلات الطلبات المجهّلة بين %d و%d يومًا. | consistent tanween ـًا |
| Account.code_sent | إذا كان البريد مسجلاً لدينا فسيصلك رمز التحقق خلال دقائق. | إذا كان البريد مسجلًا فسيصلك رمز التحقق خلال دقائق. | no first-person plural; consistent tanween ـًا |
| Account.email_invalid | أدخل بريداً إلكترونياً صحيحاً. | أدخل بريدًا إلكترونياً صحيحًا. | consistent tanween ـًا |
| Account.already_pending | طلب الحذف مسجل مسبقاً، وموعد الحذف النهائي لم يتغير. | طلب الحذف مسجل مسبقًا، وموعد الحذف النهائي لم يتغير. | consistent tanween ـًا |
| Account.deletion_requested | تم تسجيل طلب حذف الحساب. يمكنك إلغاء الطلب بتسجيل الدخول قبل موعد الحذف النهائي. | سُجّل طلب حذف الحساب. يمكنك إلغاؤه بتسجيل الدخول قبل موعد الحذف النهائي. | short passive instead of تم |
| Account.deletion_cancelled | تم إلغاء طلب حذف الحساب. | أُلغي طلب حذف الحساب. | short passive instead of تم |
| Account.deletion_code_sent | تم إرسال رمز التحقق إلى بريدك الإلكتروني. | أُرسل رمز التحقق إلى بريدك الإلكتروني. | short passive instead of تم |
| Account.notif_requested_title | تم تسجيل طلب حذف حسابك | سُجّل طلب حذف حسابك | short passive instead of تم |
| Account.notif_cancelled_title | تم إلغاء طلب حذف حسابك | أُلغي طلب حذف حسابك | short passive instead of تم |
| Account.notif_cancelled_body | سجّلت الدخول إلى حسابك، لذلك أُلغي طلب الحذف وبقي حسابك كما هو. | سجّلت الدخول إلى حسابك، فأُلغي طلب الحذف وبقي حسابك كما هو. | wording |
| AdminList.datetime_invalid | أدخل وقتاً صحيحاً بصيغة ISO 8601 بتوقيت UTC. | أدخل وقتًا صحيحًا بصيغة ISO 8601 بتوقيت UTC. | consistent tanween ـًا |
| AdminList.q_long | نص البحث أطول من 60 حرفاً. | نص البحث أطول من 60 حرفًا. | consistent tanween ـًا |
| AdminList.setting_range | القيمة يجب أن تكون عدداً صحيحاً بين %d و%d. | القيمة يجب أن تكون عددًا صحيحًا بين %d و%d. | consistent tanween ـًا |
| AdminList.export_logged | تم تسجيل عملية التصدير. | سُجّلت عملية التصدير. | short passive instead of تم |
| AdminList.idempotency_key_invalid | مفتاح منع التكرار يجب أن يتكون من 8 إلى 64 حرفاً أو رقماً. | مفتاح منع التكرار يجب أن يتكون من 8 إلى 64 حرفًا أو رقمًا. | consistent tanween ـًا |
| AdminList.idempotency_in_progress | الإرسال السابق بهذا المفتاح ما زال قيد التنفيذ. انتظر قليلاً ثم راجع سجل الإشعارات. | الإرسال السابق بهذا المفتاح ما زال قيد التنفيذ. انتظر قليلًا ثم راجع سجل الإشعارات. | consistent tanween ـًا |
| AdminList.broadcast_title_invalid | عنوان الإشعار مطلوب (بحد أقصى 120 حرفاً). | عنوان الإشعار مطلوب (بحد أقصى 120 حرفًا). | consistent tanween ـًا |
| AdminList.broadcast_link_invalid | الرابط يجب أن يكون مساراً داخلياً يبدأ بعلامة /. | الرابط يجب أن يكون مسارًا داخلياً يبدأ بعلامة /. | consistent tanween ـًا |
| AdminList.broadcast_sent | تم إرسال الإشعار الجماعي. | أُرسل الإشعار الجماعي. | short passive instead of تم |
| AdminList.broadcast_replayed | تم إرسال هذا الإشعار سابقاً. هذه هي النتيجة نفسها. | أُرسل هذا الإشعار من قبل. هذه هي النتيجة نفسها. | consistent tanween ـًا; short passive instead of تم |
| Api.ping_success | خدمة ويكس تكنولوجي تعمل بنجاح | خدمة ويكس تكنولوجي تعمل. | remove "بنجاح" filler, short passive form |
| Api.conflict | تعذر إتمام العملية بسبب تعارض في البيانات. حدّث الصفحة وحاول مرة أخرى. | تعذّر إتمام العملية بسبب تعارض في البيانات. حدّث الصفحة وحاول مرة أخرى. | تعذّر |
| Api.too_many_requests | عدد الطلبات كبير. انتظر قليلاً ثم حاول مرة أخرى. | عدد الطلبات كبير. انتظر قليلًا ثم حاول مرة أخرى. | consistent tanween ـًا |
| Api.body_invalid_json | تعذر قراءة البيانات المرسلة. حدّث الصفحة وحاول مرة أخرى. | تعذّر قراءة البيانات المرسلة. حدّث الصفحة وحاول مرة أخرى. | تعذّر |
| Api.bad_request | تعذر فهم الطلب. تحقق من البيانات وحاول مرة أخرى. | تعذّر فهم الطلب. تحقق من البيانات وحاول مرة أخرى. | تعذّر |
| Api.maintenance | الخادم في صيانة قصيرة. نعيد المحاولة تلقائيًا. | الخادم في صيانة قصيرة. جارٍ إعادة المحاولة تلقائيًا. | no first-person plural |
| Api.mail_unavailable | تعذر إرسال رمز التحقق الآن. حاول مرة أخرى بعد قليل. | تعذّر إرسال رمز التحقق الآن. حاول مرة أخرى بعد قليل. | تعذّر |
| Api.otp_sent | تم إرسال رمز التحقق إلى بريدك الإلكتروني | أُرسل رمز التحقق إلى بريدك الإلكتروني. | short passive instead of تم |
| Api.otp_invalid | الرمز غير صحيح أو منتهي الصلاحية | الرمز غير صحيح أو منتهي الصلاحية. | wording |
| Api.otp_max_attempts | تم تجاوز عدد المحاولات المسموحة، يرجى طلب رمز جديد | تجاوزت عدد المحاولات المسموح. اطلب رمزًا جديدًا. | remove يرجى (direct imperative); short passive instead of تم |
| Api.otp_cooldown | يرجى الانتظار قليلاً قبل طلب رمز جديد | انتظر قليلًا قبل طلب رمز جديد. | remove يرجى (direct imperative); consistent tanween ـًا |
| Api.name_required_new_user | يرجى إدخال اسمك لإكمال التسجيل لأول مرة | أدخل اسمك لإكمال التسجيل. | remove يرجى (direct imperative) |
| Api.google_auth_failed | تعذر التحقق من حساب Google | تعذّر التحقق من حساب Google. | تعذّر |
| Api.account_inactive | حسابك معطل مؤقتاً، يرجى التواصل مع إدارة المتجر | حسابك معطّل مؤقتًا. تواصل مع إدارة المتجر. | remove يرجى (direct imperative); consistent tanween ـًا |
| Api.refresh_token_invalid | انتهت صلاحية جلسة الدخول، يرجى تسجيل الدخول مجدداً | انتهت جلسة الدخول. سجّل الدخول من جديد. | remove يرجى (direct imperative); consistent tanween ـًا |
| Api.logged_out | تم تسجيل الخروج بنجاح | سُجّل خروجك. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.logged_out_all | تم إنهاء جميع الجلسات بنجاح | أُنهيت جميع الجلسات. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.profile_updated | تم تحديث البيانات بنجاح | حُدّثت البيانات. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.preferences_updated | تم حفظ تفضيلات الإشعارات | حُفظت تفضيلات الإشعارات. | short passive instead of تم |
| Api.account_deleted | تم إغلاق الحساب بنجاح | أُغلق الحساب. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.invalid_phone | رقم الهاتف غير صالح. أدخل رقماً سودانياً يبدأ بالرقم 09 أو 01. | رقم الهاتف غير صالح. أدخل رقمًا سودانيًا يبدأ بـ 09 أو 01. | consistent tanween ـًا |
| Api.product_not_found | الجهاز غير موجود أو تم إيقافه | الجهاز غير موجود أو موقوف. | wording |
| Api.product_created | تمت إضافة الجهاز بنجاح | أُضيف الجهاز. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.product_updated | تم تحديث بيانات الجهاز بنجاح | حُدّث الجهاز. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.product_deleted | تم حذف الجهاز بنجاح | حُذف الجهاز. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.image_uploaded | تم رفع الصور بنجاح | رُفعت الصور. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.image_deleted | تم حذف الصورة بنجاح | حُذفت الصورة. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.image_primary_set | تم تعيين الصورة كصورة رئيسية | عُيّنت الصورة الرئيسية. | short passive instead of تم |
| Api.category_created | تمت إضافة الفئة بنجاح | أُضيفت الفئة. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.category_updated | تم تحديث الفئة بنجاح | حُدّثت الفئة. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.category_deleted | تم حذف الفئة بنجاح | حُذفت الفئة. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.brand_created | تمت إضافة الماركة بنجاح | أُضيفت الماركة. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.brand_updated | تم تحديث الماركة بنجاح | حُدّثت الماركة. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.brand_deleted | تم حذف الماركة بنجاح | حُذفت الماركة. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.order_not_found | الطلب غير موجود | الطلب غير موجود. | wording |
| Api.stock_insufficient | لا يوجد مخزون كافٍ لهذا الجهاز | لا يوجد مخزون كافٍ لهذا الجهاز. | wording |
| Api.order_cancelled | تم إلغاء الطلب بنجاح | أُلغي الطلب. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.order_cannot_cancel | لا يمكن إلغاء الطلب في هذه المرحلة | لا يمكن إلغاء الطلب في هذه المرحلة. | wording |
| Api.lock_expired | انتهت مهلة تثبيت السعر لهذا الطلب | انتهت مهلة تثبيت السعر لهذا الطلب. | wording |
| Api.lock_extended | تم تمديد مهلة تثبيت السعر بنجاح | مُدّدت مهلة تثبيت السعر. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.reorder_success | تم إنشاء طلب جديد بالأسعار الحالية بنجاح | أُنشئ طلب جديد بالأسعار الحالية. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.status_transition_denied | لا يمكن تغيير حالة الطلب الحالية إلى الحالة المطلوبة | لا يمكن نقل الطلب من حالته الحالية إلى الحالة المطلوبة. | wording |
| Api.status_updated | تم تحديث حالة الطلب بنجاح | حُدّثت حالة الطلب. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.proof_uploaded | تم استلام إشعار التحويل، وهو الآن قيد المراجعة | استُلم إشعار التحويل وهو قيد المراجعة. | short passive instead of تم |
| Api.proof_not_allowed | لا يمكن رفع إشعار تحويل في حالة الطلب الحالية | لا يمكن رفع إشعار تحويل في حالة الطلب الحالية. | wording |
| Api.proof_approved | تم تأكيد الدفع بنجاح واعتماد الطلب | أُكّد الدفع واعتُمد الطلب. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.proof_rejected | تم رفض إشعار التحويل | رُفض إشعار التحويل. | short passive instead of تم |
| Api.proof_reject_note_req | سبب الرفض مطلوب لمساعدة العميل | اكتب سبب الرفض ليعرفه العميل. | wording |
| Api.proof_not_found | إشعار التحويل غير موجود | إشعار التحويل غير موجود. | wording |
| Api.settings_updated | تم تحديث الإعدادات بنجاح | حُدّثت الإعدادات. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.rate_updated | تم تحديث سعر الصرف بنجاح | حُدّث سعر الصرف. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.shipping_zone_saved | تم حفظ منطقة التوصيل بنجاح | حُفظت منطقة التوصيل. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.shipping_zone_deleted | تم حذف منطقة التوصيل بنجاح | حُذفت منطقة التوصيل. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.user_not_found | المستخدم غير موجود | المستخدم غير موجود. | wording |
| Api.user_updated | تم تحديث بيانات المستخدم بنجاح | حُدّثت بيانات المستخدم. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.role_updated | تم تغيير دور المستخدم بنجاح | غُيّر دور المستخدم. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.user_deactivated | تم تعطيل الحساب بنجاح | عُطّل الحساب. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.user_activated | تم تفعيل الحساب بنجاح | فُعّل الحساب. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.admin_created | تم تعيين المستخدم مديراً | عُيّن المستخدم مسؤولًا. | glossary: مسؤول; consistent tanween ـًا; short passive instead of تم |
| Api.notification_read | تم تحديد الإشعار كمقروء | عُلّم الإشعار كمقروء. | short passive instead of تم |
| Api.all_notifications_read | تم تحديد جميع الإشعارات كمقروءة | عُلّمت جميع الإشعارات كمقروءة. | short passive instead of تم |
| Api.payment_account_created | تمت إضافة حساب الدفع بنجاح | أُضيف حساب الدفع. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.payment_account_updated | تم تحديث بيانات حساب الدفع بنجاح | حُدّث حساب الدفع. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.payment_account_deleted | تم حذف حساب الدفع بنجاح | حُذف حساب الدفع. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.payment_account_toggled | تم تغيير حالة تفعيل حساب الدفع بنجاح | تغيّرت حالة حساب الدفع. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.payment_accounts_reordered | تم تحديث ترتيب حسابات الدفع بنجاح | حُدّث ترتيب حسابات الدفع. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.announcement_created | تم إنشاء شريط الإعلان بنجاح | أُنشئ شريط الإعلان. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.announcement_updated | تم تحديث شريط الإعلان بنجاح | حُدّث شريط الإعلان. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.announcement_deleted | تم حذف شريط الإعلان بنجاح | حُذف شريط الإعلان. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.announcement_toggled | تم تغيير حالة تفعيل شريط الإعلان بنجاح | تغيّرت حالة شريط الإعلان. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.home_section_created | تم إنشاء قسم الصفحة الرئيسية بنجاح | أُنشئ قسم الصفحة الرئيسية. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.home_section_updated | تم تحديث قسم الصفحة الرئيسية بنجاح | حُدّث قسم الصفحة الرئيسية. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.home_section_deleted | تم حذف قسم الصفحة الرئيسية بنجاح | حُذف قسم الصفحة الرئيسية. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.home_section_toggled | تم تغيير حالة تفعيل قسم الصفحة الرئيسية بنجاح | تغيّرت حالة قسم الصفحة الرئيسية. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.home_sections_reordered | تم تحديث ترتيب أقسام الصفحة الرئيسية بنجاح | حُدّث ترتيب أقسام الصفحة الرئيسية. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.faq_created | تم إنشاء السؤال الشائع بنجاح | أُنشئ السؤال الشائع. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.faq_updated | تم تحديث السؤال الشائع بنجاح | حُدّث السؤال الشائع. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.faq_deleted | تم حذف السؤال الشائع بنجاح | حُذف السؤال الشائع. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.faq_toggled | تم تغيير حالة تفعيل السؤال الشائع بنجاح | تغيّرت حالة السؤال الشائع. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.faq_reordered | تم تحديث ترتيب الأسئلة الشائعة بنجاح | حُدّث ترتيب الأسئلة الشائعة. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.page_created | تم إنشاء الصفحة بنجاح | أُنشئت الصفحة. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.page_updated | تم تحديث الصفحة بنجاح | حُدّثت الصفحة. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.page_deleted | تم حذف الصفحة بنجاح | حُذفت الصفحة. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.page_toggled | تم تغيير حالة تفعيل الصفحة بنجاح | تغيّرت حالة الصفحة. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.recent_purchase_hidden | تم تحديث حالة ظهور الطلب في شريط المشتريات | حُدّثت حالة ظهور الطلب في شريط المشتريات. | short passive instead of تم |
| Api.ticker_settings_updated | تم تحديث إعدادات شريط المشتريات بنجاح | حُدّثت إعدادات شريط المشتريات. | remove "بنجاح" filler, short passive form; short passive instead of تم |
| Api.idempotency_key_reused | مفتاح منع التكرار مستخدم مسبقاً مع طلب مختلف. | مفتاح منع التكرار مستخدم من قبل مع طلب مختلف. | consistent tanween ـًا |
| Catalog.spec_unknown | حقل مواصفات غير معروف | حقل مواصفات غير معروف. | wording |
| Catalog.spec_number | أدخل رقماً صحيحاً في حقل: %s | أدخل رقمًا صحيحًا في حقل: %s | consistent tanween ـًا |
| Catalog.spec_range | أدخل رقماً بين %s و%s في حقل: %s | أدخل رقمًا بين %s و%s في حقل: %s | consistent tanween ـًا |
| Catalog.spec_text | النص غير صالح أو طويل جداً: %s | النص غير صالح أو طويل جدًا: %s | consistent tanween ـًا |
| Catalog.spec_inactive | هذا الحقل مخفي ولا يمكن تعديله | هذا الحقل مخفي ولا يمكن تعديله. | wording |
| Catalog.req_flag | القيمة يجب أن تكون نعم أو لا | القيمة يجب أن تكون نعم أو لا. | wording |
| Catalog.req_int | أدخل رقماً صحيحاً بين %d و%d | أدخل رقمًا صحيحًا بين %d و%d. | consistent tanween ـًا |
| Catalog.req_number | أدخل رقماً | أدخل رقمًا. | consistent tanween ـًا |
| Catalog.req_key | المعرّف مطلوب: حروف إنجليزية صغيرة وأرقام وشرطة سفلية فقط | المعرّف مطلوب: حروف إنجليزية صغيرة وأرقام وشرطة سفلية فقط. | wording |
| Catalog.req_key_format | المعرّف يجب أن يبدأ بحرف إنجليزي صغير ويحوي حروفاً وأرقاماً وشرطة سفلية فقط | المعرّف يجب أن يبدأ بحرف إنجليزي صغير ويحوي حروفًا وأرقامًا وشرطة سفلية فقط. | consistent tanween ـًا |
| Catalog.req_key_reserved | هذا المعرّف محجوز، اختر معرّفاً لا ينتهي بالرمز _other | هذا المعرّف محجوز، اختر معرّفًا لا ينتهي بالرمز _other. | consistent tanween ـًا |
| Catalog.req_category | الفئة مطلوبة | الفئة مطلوبة. | wording |
| Catalog.req_type_label | الاسم مطلوب (حتى 80 حرفاً) | الاسم مطلوب (حتى 80 حرفًا). | consistent tanween ـًا |
| Catalog.req_icon | اسم الأيقونة طويل | اسم الأيقونة طويل. | wording |
| Catalog.req_locked | لا يمكن تغيير هذا الحقل بعد الإنشاء | لا يمكن تغيير هذا الحقل بعد الإنشاء. | wording |
| Catalog.req_field_type | نوع الحقل غير صالح | نوع الحقل غير صالح. | wording |
| Catalog.req_field_label | اسم الحقل مطلوب (حتى 120 حرفاً) | اسم الحقل مطلوب (حتى 120 حرفًا). | consistent tanween ـًا |
| Catalog.req_unit | الوحدة طويلة | الوحدة طويلة. | wording |
| Catalog.req_group | اسم المجموعة طويل | اسم المجموعة طويل. | wording |
| Catalog.req_group_format | اسم المجموعة: حروف إنجليزية صغيرة وأرقام وشرطة سفلية | اسم المجموعة: حروف إنجليزية صغيرة وأرقام وشرطة سفلية. | wording |
| Catalog.req_help | نص المساعدة طويل | نص المساعدة طويل. | wording |
| Catalog.req_minmax | الحد الأعلى يجب أن يكون أكبر من الحد الأدنى | الحد الأعلى يجب أن يكون أكبر من الحد الأدنى. | wording |
| Catalog.req_visible_when | شرط الظهور غير صالح | شرط الظهور غير صالح. | wording |
| Catalog.req_option_label | اسم الخيار مطلوب (حتى 60 حرفاً) | اسم الخيار مطلوب (حتى 60 حرفًا). | consistent tanween ـًا |
| Catalog.req_option_value | لا يمكن تغيير قيمة الخيار بعد إنشائه، غيّر الاسم المعروض فقط | لا يمكن تغيير قيمة الخيار بعد إنشائه، غيّر الاسم المعروض فقط. | wording |
| Catalog.req_ids | أرسل قائمة المعرّفات بالترتيب الجديد | أرسل قائمة المعرّفات بالترتيب الجديد. | wording |
| Catalog.req_ids_bad | معرّف غير صالح في القائمة | معرّف غير صالح في القائمة. | wording |
| Catalog.req_ids_dupe | قائمة تحوي معرّفات مكررة | القائمة فيها معرّفات مكررة. | wording |
| Catalog.status_invalid | الحالة يجب أن تكون: مسودة أو منشور أو مؤرشف | الحالة يجب أن تكون: مسودة أو منشور أو مؤرشف. | wording |
| Catalog.subcategory_only_accessory | النوع الفرعي خاص بالملحقات فقط | النوع الفرعي خاص بالملحقات فقط. | wording |
| Catalog.q_bad_cursor | تعذّر إكمال القائمة، حدّث الصفحة وحاول مرة أخرى | تعذّر إكمال القائمة، حدّث الصفحة وحاول مرة أخرى. | wording |
| Catalog.q_spec_unknown | هذا الخيار غير متاح للتصفية | هذا الخيار غير متاح للتصفية. | wording |
| Catalog.q_spec_value | قيمة التصفية غير صحيحة | قيمة التصفية غير صحيحة. | wording |
| Catalog.q_spec_too_many | اخترت خيارات تصفية كثيرة، قلّلها قليلاً | اخترت خيارات تصفية كثيرة، قلّلها قليلًا. | consistent tanween ـًا |
| Catalog.q_ids | اختر منتجين أو ثلاثة للمقارنة | اختر منتجين أو ثلاثة للمقارنة. | wording |
| Catalog.q_ids_missing | بعض المنتجات لم تعد متاحة للمقارنة | بعض المنتجات لم تعد متاحة للمقارنة. | wording |
| Catalog.q_short | اكتب حرفين على الأقل للبحث | اكتب حرفين على الأقل للبحث. | wording |
| Catalog.q_type_unknown | نوع المنتج غير معروف | نوع المنتج غير معروف. | wording |
| Email.template_unknown | الرسالة «%s» غير موجودة أو لا يمكن إيقافها، فرموز التحقق تُرسل دائماً. | الرسالة «%s» غير موجودة أو لا يمكن إيقافها، فرموز التحقق تُرسل دائمًا. | consistent tanween ـًا |
| Email.test_body | وصلت هذه الرسالة التجريبية بنجاح. | وصلت هذه الرسالة التجريبية. | remove "بنجاح" filler, short passive form |
| Email.test_sent | تم إرسال الرسالة التجريبية إلى بريدك. | أُرسلت الرسالة التجريبية إلى بريدك. | short passive instead of تم |
| Email.test_failed | تعذر إرسال الرسالة التجريبية. راجع إعدادات البريد في الخادم. | تعذّر إرسال الرسالة التجريبية. راجع إعدادات البريد في الخادم. | تعذّر |
| Email.test_rate | وصلت إلى الحد المسموح للرسائل التجريبية (3 في الساعة). أعد المحاولة لاحقاً. | وصلت إلى الحد المسموح للرسائل التجريبية (3 في الساعة). أعد المحاولة لاحقًا. | consistent tanween ـًا |
| Email.test_quota | تم بلوغ حد الإرسال الحالي. أعد المحاولة بعد انتهاء الساعة أو اليوم. | بلغ الإرسال الحد الحالي. أعد المحاولة بعد انتهاء الساعة أو اليوم. | short passive instead of تم |
| ErrorLookup.hint_mail | تعذر إرسال البريد من الخادم. راجع إعدادات البريد. | تعذّر إرسال البريد من الخادم. راجع إعدادات البريد. | تعذّر |
| ErrorLookup.hint_other | تعذر فهم الطلب. راجع المسار والبيانات المرسلة. | تعذّر فهم الطلب. راجع المسار والبيانات المرسلة. | تعذّر |
| Hosting.disk_full | مساحة التخزين المخصصة للمتجر ممتلئة تقريباً، لذلك تعذر رفع الملف. أعد المحاولة لاحقاً أو تواصل مع المتجر. | مساحة التخزين الخاصة بالمتجر شبه ممتلئة، لذا تعذّر رفع الملف. أعد المحاولة لاحقًا أو تواصل مع المتجر. | consistent tanween ـًا; تعذّر |
| Media.text_shape | أدخل نصاً صحيحاً. | أدخل نصًا صحيحًا. | consistent tanween ـًا |
| Media.text_long | النص أطول من الحد المسموح (%d حرفاً). | النص أطول من الحد المسموح (%d حرفًا). | consistent tanween ـًا |
| Media.tags_invalid | الوسوم قائمة من 10 وسوم كحد أقصى، وكل وسم لا يزيد عن 30 حرفاً ولا يحتوي فاصلة. | الوسوم قائمة من 10 وسوم كحد أقصى، وكل وسم لا يزيد عن 30 حرفًا ولا يحتوي فاصلة. | consistent tanween ـًا |
| Media.library_full | وصلت المكتبة إلى الحد الأقصى (%d صورة). احذف صوراً غير مستخدمة ثم أعد المحاولة. | وصلت المكتبة إلى الحد الأقصى (%d صورة). احذف صورًا غير مستخدمة ثم أعد المحاولة. | consistent tanween ـًا |
| Media.uploaded | تم رفع الصور. | رُفعت الصور. | short passive instead of تم |
| Media.duplicate_note | الصورة موجودة في المكتبة مسبقاً. | الصورة موجودة في المكتبة مسبقًا. | consistent tanween ـًا |
| Media.updated | تم تحديث بيانات الصورة. | حُدّثت بيانات الصورة. | short passive instead of تم |
| Media.in_use | لا يمكن حذف الصورة لأنها مستخدمة في %d موضع. أزلها من هذه المواضع أولاً. | لا يمكن حذف الصورة لأنها مستخدمة في %d موضع. أزلها من هذه المواضع أولًا. | consistent tanween ـًا |
| Media.deleted | تم نقل الصورة إلى المحذوفات، ويمكن استعادتها خلال 30 يوماً. | نُقلت الصورة إلى المحذوفات. يمكن استعادتها خلال 30 يومًا. | consistent tanween ـًا; short passive instead of تم |
| Media.restored | تمت استعادة الصورة. | استُعيدت الصورة. | short passive instead of تم |
| Media.use_promotion | عرض ترويجي | إعلان | wording |
| Media.use_brand | علامة تجارية | ماركة | wording |
| Notify.lockExtended | تم تمديد مدة تثبيت السعر حتى {time}. | مُدّدت مدة تثبيت السعر حتى {time}. | short passive instead of تم |
| Notify.lockExtendedTitle | تم تمديد تثبيت السعر | مُدّد تثبيت السعر | short passive instead of تم |
| Notify.transferRejected | تعذر قبول إشعار التحويل للطلب رقم {order_number}. السبب: {reason} | تعذّر قبول إشعار التحويل للطلب رقم {order_number}. السبب: {reason} | تعذّر |
| Notify.unclear_receipt | صورة الإشعار غير واضحة، يرجى رفع صورة أوضح. | صورة الإشعار غير واضحة. ارفع صورة أوضح. | remove يرجى (direct imperative) |
| Notify.rejectTextTooLong | نص السبب يجب ألا يزيد على {max} حرفاً. | نص السبب يجب ألا يزيد على {max} حرفًا. | consistent tanween ـًا |
| Store.product_id_invalid | اختر منتجاً صحيحاً. | اختر منتجًا صحيحًا. | consistent tanween ـًا |
| Store.wishlist_full | وصلت قائمة المفضلة إلى الحد الأقصى (%d). احذف منتجاً ثم أعد المحاولة. | وصلت قائمة المفضلة إلى الحد الأقصى (%d). احذف منتجًا ثم أعد المحاولة. | consistent tanween ـًا |
| Store.wishlist_added | تمت إضافة المنتج إلى المفضلة. | أُضيف المنتج إلى المفضلة. | short passive instead of تم |
| Store.wishlist_removed | تمت إزالة المنتج من المفضلة. | أُزيل المنتج من المفضلة. | short passive instead of تم |
| Store.alert_created | تم تفعيل التنبيه. | فُعّل التنبيه. | short passive instead of تم |
| Store.alert_deleted | تم حذف التنبيه. | حُذف التنبيه. | short passive instead of تم |
| Store.alert_target_invalid | أدخل سعراً مستهدفاً صحيحاً (ج.س). | أدخل سعرًا مستهدفًا صحيحًا (ج.س). | consistent tanween ـًا |
| Store.alert_in_stock_now | المنتج متوفر حالياً، يمكنك طلبه الآن. | المنتج متوفر حاليًا. يمكنك طلبه الآن. | wording |
| Store.alert_limit | وصلت إلى الحد الأقصى للتنبيهات (%d). احذف تنبيهاً ثم أعد المحاولة. | وصلت إلى الحد الأقصى للتنبيهات (%d). احذف تنبيهًا ثم أعد المحاولة. | consistent tanween ـًا |
| Store.coupon_items_required | أضف منتجاً واحداً على الأقل إلى السلة. | أضف منتجًا واحدًا على الأقل إلى السلة. | consistent tanween ـًا |
| Store.coupon_code_taken | هذا الرمز مستخدم بالفعل، اختر رمزاً آخر. | هذا الرمز مستخدم من قبل. اختر رمزًا آخر. | consistent tanween ـًا |
| Store.coupon_code_locked | لا يمكن تغيير الرمز بعد استخدامه، أوقف الرمز وأنشئ رمزاً جديداً. | لا يمكن تغيير الرمز بعد استخدامه، أوقف الرمز وأنشئ رمزًا جديدًا. | consistent tanween ـًا |
| Store.coupon_code_format | الرمز من 3 إلى 32 حرفاً إنجليزياً أو رقماً أو شرطة. | الرمز من 3 إلى 32 حرفًا إنجليزياً أو رقمًا أو شرطة. | consistent tanween ـًا |
| Store.coupon_value_invalid | أدخل قيمة الخصم رقماً صحيحاً. | أدخل قيمة الخصم رقمًا صحيحًا. | consistent tanween ـًا |
| Store.coupon_number_invalid | أدخل رقماً صحيحاً. | أدخل رقمًا صحيحًا. | consistent tanween ـًا |
| Store.coupon_saved | تم حفظ رمز الخصم. | حُفظ رمز الخصم. | short passive instead of تم |
| Store.coupon_deleted | تم حذف رمز الخصم. | حُذف رمز الخصم. | short passive instead of تم |
| Store.cfg_hours | ساعات العمل غير صالحة: استخدم أيام الأسبوع من 1 إلى 7 وأوقاتاً بالصيغة 09:00. | ساعات العمل غير صالحة: استخدم أيام الأسبوع من 1 إلى 7 وأوقاتًا بالصيغة 09:00. | consistent tanween ـًا |
| Store.cfg_flags | خيارات الميزات غير صالحة: استخدم أسماء معروفة وقيماً نعم أو لا. | خيارات الميزات غير صالحة: استخدم أسماء معروفة وقيمًا نعم أو لا. | consistent tanween ـًا |
| Store.cfg_store_url | رابط المتجر غير صالح: يجب أن يبدأ بالرمز https:// أو اتركه فارغاً. | رابط المتجر غير صالح: يجب أن يبدأ بالرمز https:// أو اتركه فارغًا. | consistent tanween ـًا |
| Store.rev_email | أدخل بريداً إلكترونياً صحيحاً لحساب المراجعة. | أدخل بريدًا إلكترونياً صحيحًا لحساب المراجعة. | consistent tanween ـًا |
| Store.rev_code | رمز الدخول من 10 إلى 64 حرفاً إنجليزياً أو رقماً. | رمز الدخول من 10 إلى 64 حرفًا إنجليزياً أو رقمًا. | consistent tanween ـًا |
| Store.rev_not_customer | لا يمكن استخدام بريد موظف أو مدير كحساب مراجعة. | لا يمكن استخدام بريد موظف أو مسؤول كحساب مراجعة. | glossary: مسؤول |
| Validation.noRuleSets | لم يتم تحديد مجموعات قواعد في إعدادات التحقق. | لم تُحدَّد مجموعات قواعد للتحقق. | wording |
| Validation.groupNotArray | مجموعة القواعد "{0}" يجب أن تكون مصفوفة. | مجموعة القواعد "{0}" ليست مصفوفة. | wording |
| Validation.alpha | حقل {field} يجب أن يحتوي على أحرف هجائية فقط. | يقبل {field} الأحرف فقط. | remove calque / fix grammar |
| Validation.alpha_dash | حقل {field} يجب أن يحتوي على أحرف وأرقام وشرطات وشرطات سفلية فقط. | يقبل {field} الأحرف والأرقام والشرطات فقط. | remove calque / fix grammar |
| Validation.alpha_numeric | حقل {field} يجب أن يحتوي على أحرف وأرقام فقط. | يقبل {field} الأحرف والأرقام فقط. | remove calque / fix grammar |
| Validation.alpha_numeric_punct | حقل {field} يجب أن يحتوي على أحرف وأرقام ومسافات وعلامات ترقيم مسموحة فقط. | يقبل {field} الأحرف والأرقام والمسافات وعلامات الترقيم المسموحة فقط. | remove calque / fix grammar |
| Validation.alpha_numeric_space | حقل {field} يجب أن يحتوي على أحرف وأرقام ومسافات فقط. | يقبل {field} الأحرف والأرقام والمسافات فقط. | remove calque / fix grammar |
| Validation.alpha_space | حقل {field} يجب أن يحتوي على أحرف ومسافات فقط. | يقبل {field} الأحرف والمسافات فقط. | remove calque / fix grammar |
| Validation.decimal | حقل {field} يجب أن يحتوي على رقم عشري. | أدخل في {field} عددًا عشريًا. | remove calque / fix grammar |
| Validation.differs | حقل {field} يجب أن يختلف عن حقل {param}. | يجب أن تختلف قيمة {field} عن {param}. | remove calque / fix grammar |
| Validation.equals | حقل {field} يجب أن يتطابق تماماً مع: {param}. | يجب أن تساوي قيمة {field} القيمة: {param}. | remove calque / fix grammar; consistent tanween ـًا |
| Validation.exact_length | حقل {field} يجب أن يكون بطول {param} حرفاً بالضبط. | يجب أن يساوي طول {field} {param} من الأحرف. | remove calque / fix grammar; consistent tanween ـًا |
| Validation.field_exists | حقل {field} يجب أن يكون موجوداً. | الحقل {field} غير موجود. | remove calque / fix grammar; consistent tanween ـًا |
| Validation.greater_than | حقل {field} يجب أن يحتوي على قيمة أكبر من {param}. | يجب أن تزيد قيمة {field} على {param}. | remove calque / fix grammar |
| Validation.greater_than_equal_to | حقل {field} يجب أن يحتوي على قيمة أكبر من أو تساوي {param}. | يجب ألا تقل قيمة {field} عن {param}. | remove calque / fix grammar |
| Validation.hex | حقل {field} يجب أن يحتوي على أحرف ست عشرية فقط. | يقبل {field} الأرقام والأحرف من a إلى f فقط. | remove calque / fix grammar |
| Validation.in_list | حقل {field} يجب أن يكون إحدى القيم الآتية: {param}. | اختر لـ {field} قيمة من القائمة: {param}. | remove calque / fix grammar |
| Validation.integer | حقل {field} يجب أن يحتوي على عدد صحيح. | أدخل في {field} عددًا صحيحًا. | remove calque / fix grammar |
| Validation.is_natural | حقل {field} يجب أن يحتوي على أرقام فقط. | أدخل في {field} أرقامًا فقط. | remove calque / fix grammar |
| Validation.is_natural_no_zero | حقل {field} يجب أن يحتوي على أرقام أكبر من الصفر. | أدخل في {field} عددًا أكبر من الصفر. | remove calque / fix grammar |
| Validation.is_not_unique | حقل {field} يجب أن يحتوي على قيمة مسجلة مسبقاً في قاعدة البيانات. | قيمة {field} غير موجودة. | remove calque / fix grammar; consistent tanween ـًا |
| Validation.is_unique | حقل {field} يجب أن يحتوي على قيمة فريدة غير مكررة. | قيمة {field} مستخدمة من قبل. | remove calque / fix grammar |
| Validation.less_than | حقل {field} يجب أن يحتوي على قيمة أقل من {param}. | يجب أن تقل قيمة {field} عن {param}. | remove calque / fix grammar |
| Validation.less_than_equal_to | حقل {field} يجب أن يحتوي على قيمة أقل من أو تساوي {param}. | يجب ألا تزيد قيمة {field} على {param}. | remove calque / fix grammar |
| Validation.matches | حقل {field} لا يتطابق مع حقل {param}. | قيمة {field} لا تطابق {param}. | wording |
| Validation.max_length | حقل {field} لا يمكن أن يتجاوز {param} حرفاً. | لا يزيد طول {field} على {param} من الأحرف. | consistent tanween ـًا |
| Validation.min_length | حقل {field} يجب أن يكون بطول {param} أحرف على الأقل. | لا يقل طول {field} عن {param} من الأحرف. | remove calque / fix grammar |
| Validation.not_equals | حقل {field} لا يمكن أن يكون: {param}. | لا يمكن أن تكون قيمة {field}: {param}. | wording |
| Validation.not_in_list | حقل {field} يجب ألا يكون إحدى القيم الآتية: {param}. | لا يمكن أن تكون قيمة {field} إحدى القيم: {param}. | wording |
| Validation.numeric | حقل {field} يجب أن يحتوي على أرقام فقط. | أدخل في {field} أرقامًا فقط. | remove calque / fix grammar |
| Validation.regex_match | حقل {field} ليس بالصيغة الصحيحة. | صيغة {field} غير صحيحة. | wording |
| Validation.required_with | حقل {field} مطلوب عند وجود {param}. | {field} مطلوب عند وجود {param}. | wording |
| Validation.required_without | حقل {field} مطلوب عند عدم وجود {param}. | {field} مطلوب عند غياب {param}. | wording |
| Validation.string | حقل {field} يجب أن يكون نصاً صالحاً. | أدخل في {field} نصًا صالحًا. | remove calque / fix grammar; consistent tanween ـًا |
| Validation.timezone | حقل {field} يجب أن يكون منطقة زمنية صالحة. | المنطقة الزمنية في {field} غير صالحة. | remove calque / fix grammar |
| Validation.valid_base64 | حقل {field} يجب أن يكون نص base64 صالح. | نص base64 في {field} غير صالح. | remove calque / fix grammar |
| Validation.valid_email | حقل {field} يجب أن يحتوي على عنوان بريد إلكتروني صالح. | أدخل في {field} بريدًا إلكترونيًا صالحًا. | remove calque / fix grammar |
| Validation.valid_emails | حقل {field} يجب أن يحتوي على عناوين بريد إلكتروني صالحة. | أدخل في {field} عناوين بريد إلكتروني صالحة. | remove calque / fix grammar |
| Validation.valid_ip | حقل {field} يجب أن يحتوي على عنوان IP صالح. | عنوان IP في {field} غير صالح. | remove calque / fix grammar |
| Validation.valid_url | حقل {field} يجب أن يحتوي على رابط URL صالح. | الرابط في {field} غير صالح. | remove calque / fix grammar |
| Validation.valid_url_strict | حقل {field} يجب أن يحتوي على رابط صالح. | الرابط في {field} غير صالح. | remove calque / fix grammar |
| Validation.valid_date | حقل {field} يجب أن يحتوي على تاريخ صالح. | التاريخ في {field} غير صالح. | remove calque / fix grammar |
| Validation.valid_json | حقل {field} يجب أن يحتوي على نص JSON صالح. | نص JSON في {field} غير صالح. | remove calque / fix grammar |
| Validation.valid_cc_number | حقل {field} لا يحتوي على رقم بطاقة صالح. | رقم البطاقة في {field} غير صالح. | remove calque / fix grammar |
| Validation.uploaded | الملف في حقل {field} غير صالح أو لم يتم رفعه. | تعذّر رفع الملف. اختر ملفًا آخر. | wording |
| Validation.max_size | الملف في حقل {field} يتجاوز الحجم الأقصى المسموح به. | حجم الملف في {field} أكبر من المسموح. | wording |
| Validation.is_image | الملف في حقل {field} ليس صورة صالحة. | الملف في {field} ليس صورة صالحة. | wording |
| Validation.mime_in | نوع الملف في حقل {field} غير مسموح به. | نوع الملف في {field} غير مسموح. | wording |
| Validation.ext_in | امتداد الملف في حقل {field} غير مسموح به. | امتداد الملف في {field} غير مسموح. | wording |
| Validation.max_dims | أبعاد الصورة في حقل {field} تتجاوز الطول أو العرض المسموح به. | أبعاد الصورة في {field} أكبر من المسموح. | wording |
| Validation.min_dims | أبعاد الصورة في حقل {field} أصغر من الطول أو العرض المطلوب. | أبعاد الصورة في {field} أصغر من المطلوب. | wording |
| app/Libraries/PromotionRules.php:162 | $e['title'] = 'العنوان يجب ألا يتجاوز ' . self::MAX_TITLE . ' حرفاً'; | $e['title'] = 'العنوان يجب ألا يتجاوز ' . self::MAX_TITLE . ' حرفًا'; | consistent tanween ـًا |
| app/Libraries/PromotionRules.php:169 | $e['subtitle'] = 'الوصف يجب ألا يزيد عن ' . self::MAX_SUBTITLE . ' حرفاً'; | $e['subtitle'] = 'الوصف يجب ألا يزيد عن ' . self::MAX_SUBTITLE . ' حرفًا'; | consistent tanween ـًا |
| app/Libraries/PromotionRules.php:172 | $e['badge_text'] = 'الشارة يجب ألا تزيد عن 24 حرفاً'; | $e['badge_text'] = 'الشارة يجب ألا تزيد عن 24 حرفًا'; | consistent tanween ـًا |
| app/Libraries/PromotionRules.php:175 | $e['cta_label'] = 'نص الزر يجب ألا يزيد عن 24 حرفاً'; | $e['cta_label'] = 'نص الزر يجب ألا يزيد عن 24 حرفًا'; | consistent tanween ـًا |
| app/Libraries/PromotionRules.php:208 | $e['action_value'] = 'أدخل رابطاً صحيحاً يبدأ https://'; | $e['action_value'] = 'أدخل رابطًا صحيحًا يبدأ https://'; | consistent tanween ـًا |
| app/Libraries/SpecSchema.php:106 | ['key' => 'battery_hours', 'label' => 'البطارية (ساعات تقريباً)', 'input' => 'number', 'min' => 1, 'max' => 24, 'unit' => 'ساعة', 'group' => 'extra'], | ['key' => 'battery_hours', 'label' => 'البطارية (ساعات تقريبًا)', 'input' => 'number', 'min' => 1, 'max' => 24, 'unit' => 'ساعة', 'group' => 'extra'], | consistent tanween ـًا |
| app/Libraries/SpecSchema.php:115 | ['label' => 'البطارية', 'icon' => 'battery', 'value' => '{battery_hours.raw} ساعة تقريباً'], | ['label' => 'البطارية', 'icon' => 'battery', 'value' => '{battery_hours.raw} ساعة تقريبًا'], | consistent tanween ـًا |
| app/Libraries/SpecSchema.php:124 | 'hint_images' => 'ننصح برفع 4 صور على الأقل: الشاشة، الخلف، الجانبين', | 'hint_images' => 'يُفضّل رفع 4 صور على الأقل: الشاشة، الخلف، الجانبين', | no first-person plural |
| app/Libraries/SpecSchema.php:155 | 'hint_images' => 'ننصح برفع 3 صور على الأقل: المنتج من الأمام، من الجانب، والعبوة', | 'hint_images' => 'يُفضّل رفع 3 صور على الأقل: المنتج من الأمام، من الجانب، والعبوة', | no first-person plural |
| app/Libraries/SpecSchema.php:261 | $errors[$key] = sprintf('أدخل رقماً بين %s و%s في حقل: %s', $f['min'] ?? 0, $f['max'] ?? '∞', $f['label']); | $errors[$key] = sprintf('أدخل رقمًا بين %s و%s في حقل: %s', $f['min'] ?? 0, $f['max'] ?? '∞', $f['label']); | consistent tanween ـًا |
| app/Libraries/SpecSchema.php:271 | $errors[$key] = 'النص طويل جداً: ' . $f['label']; | $errors[$key] = 'النص طويل جدًا: ' . $f['label']; | consistent tanween ـًا |
| app/Libraries/SpecSchema.php:338 | // A part with literal text but no resolved placeholder ("ساعة تقريباً" alone) is dropped. | // A part with literal text but no resolved placeholder ("ساعة تقريبًا" alone) is dropped. | consistent tanween ـًا |
| app/Services/AnnouncementService.php:92 | $errors['link_url'] = 'رابط الإعلان غير صالح. استخدم رابطاً داخلياً أو رابطاً كاملاً.'; | $errors['link_url'] = 'رابط الإعلان غير صالح. استخدم رابطًا داخلياً أو رابطًا كاملًا.'; | consistent tanween ـًا |
| app/Services/AnnouncementService.php:99 | throw new ValidationFailedException('يرجى التحقق من حقول الإعلان.', $errors); | throw new ValidationFailedException('تحقق من حقول الإعلان.', $errors); | remove يرجى (direct imperative) |
| app/Services/AnnouncementService.php:161 | 'link_url' => 'رابط الإعلان غير صالح. استخدم رابطاً داخلياً أو رابطاً كاملاً.', | 'link_url' => 'رابط الإعلان غير صالح. استخدم رابطًا داخلياً أو رابطًا كاملًا.', | consistent tanween ـًا |
| app/Services/AppConfigService.php:16 | public const DEFAULT_MAINTENANCE_AR = 'المتجر في صيانة قصيرة. نعود قريباً.'; | public const DEFAULT_MAINTENANCE_AR = 'المتجر في صيانة قصيرة. سيعود قريبًا.'; | no first-person plural; consistent tanween ـًا |
| app/Services/ContentService.php:79 | throw new ValidationFailedException('يرجى التحقق من حقول القسم.', $errors); | throw new ValidationFailedException('تحقق من حقول القسم.', $errors); | remove يرجى (direct imperative) |
| app/Services/ContentService.php:217 | throw new ValidationFailedException('يرجى التحقق من حقول السؤال والإجابة.', $errors); | throw new ValidationFailedException('تحقق من حقول السؤال والإجابة.', $errors); | remove يرجى (direct imperative) |
| app/Services/ImageService.php:84 | throw new ValidationFailedException(['image' => 'تعذّر حفظ الصورة، يرجى المحاولة مرة أخرى.']); | throw new ValidationFailedException(['image' => 'تعذّر حفظ الصورة. حاول مرة أخرى.']); | remove يرجى (direct imperative) |
| app/Services/ImageService.php:367 | throw new ValidationFailedException(['image' => 'نوع الملف غير مدعوم، يرجى رفع صورة بصيغة JPG أو PNG أو WebP']); | throw new ValidationFailedException(['image' => 'نوع الملف غير مدعوم. ارفع صورة بصيغة JPG أو PNG أو WebP.']); | remove يرجى (direct imperative) |
| app/Services/ImageService.php:396 | throw new ValidationFailedException([$field => 'تعذّر حفظ الصورة، يرجى المحاولة مرة أخرى.'], 'تعذّر حفظ الصورة، يرجى المحاولة مرة أخرى.'); | throw new ValidationFailedException([$field => 'تعذّر حفظ الصورة. حاول مرة أخرى.'], 'تعذّر حفظ الصورة. حاول مرة أخرى.'); | remove يرجى (direct imperative) |
| app/Services/ImageService.php:418 | return $reject('تعذّرت قراءة الصورة، يرجى رفع صورة بصيغة JPG أو PNG أو WebP.'); | return $reject('تعذّرت قراءة الصورة. ارفع صورة بصيغة JPG أو PNG أو WebP.'); | remove يرجى (direct imperative) |
| app/Services/ImageService.php:425 | return $reject('أبعاد الصورة كبيرة جداً، يرجى رفع صورة أصغر.'); | return $reject('أبعاد الصورة كبيرة جدًا. ارفع صورة أصغر.'); | remove يرجى (direct imperative); consistent tanween ـًا |
| app/Services/ImageService.php:429 | return $reject('تعذّرت معالجة الصورة على الخادم حالياً، يرجى المحاولة لاحقاً.'); | return $reject('تعذّرت معالجة الصورة على الخادم الآن. حاول لاحقًا.'); | remove يرجى (direct imperative); consistent tanween ـًا |
| app/Services/ImageService.php:440 | return $reject('تعذّرت قراءة الصورة، يرجى رفع صورة بصيغة JPG أو PNG أو WebP.'); | return $reject('تعذّرت قراءة الصورة. ارفع صورة بصيغة JPG أو PNG أو WebP.'); | remove يرجى (direct imperative) |
| app/Services/Installer.php:38 | throw new ValidationFailedException(['admin_email' => 'بريد المدير مطلوب ويجب أن يكون صحيحاً.']); | throw new ValidationFailedException(['admin_email' => 'بريد المسؤول مطلوب ويجب أن يكون صحيحًا.']); | glossary: مسؤول; consistent tanween ـًا |
| app/Services/Installer.php:44 | throw new \App\Exceptions\ConflictException('تم التثبيت مسبقاً.'); | throw new \App\Exceptions\ConflictException('تم التثبيت مسبقًا.'); | consistent tanween ـًا; short passive instead of تم |
| app/Services/Installer.php:70 | 'name'                => trim($adminName) !== '' ? trim($adminName) : 'مدير المتجر', | 'name'                => trim($adminName) !== '' ? trim($adminName) : 'مسؤول المتجر', | glossary: مسؤول |
| app/Services/IntegrityService.php:99 | 'message'      => "إشعار معلق #{$row['proof_id']} لطلب بحالة {$row['order_status']} بدلاً من payment_review", | 'message'      => "إشعار معلق #{$row['proof_id']} لطلب بحالة {$row['order_status']} بدلًا من payment_review", | consistent tanween ـًا |
| app/Services/MailService.php:196 | $this->markFailed($item, 'تعذر إرسال البريد عبر الخادم'); | $this->markFailed($item, 'تعذّر إرسال البريد عبر الخادم'); | تعذّر |
| app/Services/OrderService.php:89 | $msg = (string) $this->settingService->get('orders_disabled_message', 'استقبال الطلبات متوقف مؤقتاً في الوقت الحالي، نعتذر عن الإزعاج.'); | $msg = (string) $this->settingService->get('orders_disabled_message', 'استقبال الطلبات متوقف مؤقتًا.'); | no first-person plural; consistent tanween ـًا |
| app/Services/OrderService.php:121 | 'contact_phone' => 'يرجى إدخال رقم سوداني صحيح (09 / 01).', | 'contact_phone' => 'أدخل رقمًا سودانيًا صحيحًا (09 أو 01).', | remove يرجى (direct imperative) |
| app/Services/OrderService.php:190 | 'idempotency_key' => 'يجب أن يتكون المفتاح من 8 إلى 64 حرفاً أو رقماً.', | 'idempotency_key' => 'يجب أن يتكون المفتاح من 8 إلى 64 حرفًا أو رقمًا.', | consistent tanween ـًا |
| app/Services/OrderService.php:210 | throw new ConflictException('لديك عدد كبير من الطلبات غير المكتملة. أكمل الدفع أو ألغِ بعضها أولاً.'); | throw new ConflictException('لديك عدد كبير من الطلبات غير المكتملة. أكمل الدفع أو ألغِ بعضها أولًا.'); | consistent tanween ـًا |
| app/Services/OrderService.php:612 | throw new ConflictException('تعذر إلغاء الطلب، قد تكون حالته قد تغيرت بالفعل.'); | throw new ConflictException('تعذّر إلغاء الطلب، قد تكون حالته قد تغيرت بالفعل.'); | تعذّر |
| app/Services/OrderService.php:1230 | throw new ConflictException('يجب مراجعة إشعار التحويل واعتماده أولاً.'); | throw new ConflictException('يجب مراجعة إشعار التحويل واعتماده أولًا.'); | consistent tanween ـًا |
| app/Services/OrderService.php:1265 | throw new ConflictException('تغيرت حالة الطلب أثناء المعالجة، يرجى تحديث الصفحة والمحاولة مجدداً.'); | throw new ConflictException('تغيّرت حالة الطلب أثناء المعالجة. حدّث الصفحة وحاول مجددًا.'); | remove يرجى (direct imperative); consistent tanween ـًا |
| app/Services/OrderService.php:1430 | throw new ConflictException('تغيرت حالة الطلب أثناء المعالجة، يرجى تحديث الصفحة والمحاولة مجدداً.'); | throw new ConflictException('تغيّرت حالة الطلب أثناء المعالجة. حدّث الصفحة وحاول مجددًا.'); | remove يرجى (direct imperative); consistent tanween ـًا |
| app/Services/OrderService.php:1547 | throw new ConflictException('الطلب يحتوي على إشعار تحويل قيد المراجعة ولا يعتبر يتيماً.'); | throw new ConflictException('الطلب يحتوي على إشعار تحويل قيد المراجعة ولا يعتبر يتيمًا.'); | remove calque / fix grammar; consistent tanween ـًا |
| app/Services/OrderService.php:1619 | throw new ConflictException('تغيرت حالة الطلب أثناء المعالجة، يرجى تحديث الصفحة والمحاولة مجدداً.'); | throw new ConflictException('تغيّرت حالة الطلب أثناء المعالجة. حدّث الصفحة وحاول مجددًا.'); | remove يرجى (direct imperative); consistent tanween ـًا |
| app/Services/OtpService.php:68 | throw new TooManyRequestsException(3600, 'تجاوزت الحد المسموح من طلبات رمز التحقق، يرجى المحاولة لاحقاً.'); | throw new TooManyRequestsException(3600, 'تجاوزت الحد المسموح من طلبات رمز التحقق. حاول لاحقًا.'); | remove يرجى (direct imperative); consistent tanween ـًا |
| app/Services/PageService.php:116 | throw new ValidationFailedException('يرجى التحقق من حقول الصفحة.', $errors); | throw new ValidationFailedException('تحقق من حقول الصفحة.', $errors); | remove يرجى (direct imperative) |
| app/Services/PageService.php:140 | throw new ValidationFailedException('يرجى التحقق من حقول الصفحة.', $errors); | throw new ValidationFailedException('تحقق من حقول الصفحة.', $errors); | remove يرجى (direct imperative) |
| app/Services/PageService.php:214 | throw new ValidationFailedException('يرجى التحقق من حقول الصفحة.', $errors); | throw new ValidationFailedException('تحقق من حقول الصفحة.', $errors); | remove يرجى (direct imperative) |
| app/Services/PaymentAccountService.php:93 | throw new ValidationFailedException('يرجى التحقق من صحة حقول حساب الدفع.', $errors); | throw new ValidationFailedException('تحقق من حقول حساب الدفع.', $errors); | remove يرجى (direct imperative) |
| app/Services/PaymentAccountService.php:319 | 'يتطلب تعديل بيانات الدفع تأكيداً صريحاً نظراً لحساسية وأهمية الحسابات البنكية.', | 'يتطلب تعديل بيانات الدفع تأكيدًا صريحًا نظرًا لحساسية وأهمية الحسابات البنكية.', | consistent tanween ـًا |
| app/Services/PaymentProofService.php:113 | throw new ValidationFailedException(['proof_image' => 'الملف ليس صورة صالحة. ارفع صورة JPG أو PNG أو WebP.'], 'يرجى إرفاق صورة إشعار التحويل البنكي.'); | throw new ValidationFailedException(['proof_image' => 'الملف ليس صورة صالحة. ارفع صورة JPG أو PNG أو WebP.'], 'أرفق صورة إشعار التحويل.'); | remove يرجى (direct imperative) |
| app/Services/PaymentProofService.php:150 | throw new \RuntimeException('تعذر حفظ إشعار التحويل. حاول مرة أخرى.'); | throw new \RuntimeException('تعذّر حفظ إشعار التحويل. حاول مرة أخرى.'); | تعذّر |
| app/Services/PaymentProofService.php:197 | throw new \RuntimeException('تعذر حفظ إشعار التحويل. حاول مرة أخرى.'); | throw new \RuntimeException('تعذّر حفظ إشعار التحويل. حاول مرة أخرى.'); | تعذّر |
| app/Services/PaymentProofService.php:386 | throw new ConflictException('تمت مراجعة هذا الإشعار مسبقاً.'); | throw new ConflictException('تمت مراجعة هذا الإشعار مسبقًا.'); | consistent tanween ـًا; short passive instead of تم |
| app/Services/PaymentProofService.php:415 | throw new ConflictException('تمت مراجعة هذا الإشعار مسبقاً.'); | throw new ConflictException('تمت مراجعة هذا الإشعار مسبقًا.'); | consistent tanween ـًا; short passive instead of تم |
| app/Services/PaymentProofService.php:459 | $eventNote = 'تم رفض إشعار التحويل البنكي. يرجى رفع إشعار تحويل صحيح قبل انتهاء فترة تثبيت السعر.'; | $eventNote = 'رُفض إشعار التحويل. ارفع إشعار تحويل صحيحًا قبل انتهاء مهلة تثبيت السعر.'; | remove يرجى (direct imperative); short passive instead of تم |
| app/Services/PaymentProofService.php:481 | $eventNote = 'تم رفض إشعار التحويل البنكي، ونظراً لانتهاء فترة تثبيت السعر فقد تم إلغاء الطلب وإعادة المنتجات إلى المخزون.'; | $eventNote = 'تم رفض إشعار التحويل البنكي، ونظرًا لانتهاء فترة تثبيت السعر فقد تم إلغاء الطلب وإعادة المنتجات إلى المخزون.'; | consistent tanween ـًا; short passive instead of تم |
| app/Services/PaymentProofService.php:544 | title: 'تعذر تأكيد إشعار التحويل البنكي', | title: 'تعذّر تأكيد إشعار التحويل البنكي', | تعذّر |
| app/Services/ProductService.php:882 | $errors['name'] = 'اسم الجهاز طويل جداً'; | $errors['name'] = 'اسم الجهاز طويل جدًا'; | consistent tanween ـًا |
| app/Services/ProductService.php:891 | $errors['price_aed'] = 'السعر مطلوب ويجب أن يكون رقماً صحيحاً أكبر من صفر'; | $errors['price_aed'] = 'السعر مطلوب ويجب أن يكون رقمًا صحيحًا أكبر من صفر'; | consistent tanween ـًا |
| app/Services/ProductService.php:897 | $errors['compare_at_price'] = 'السعر قبل الخصم يجب أن يكون رقماً صحيحاً'; | $errors['compare_at_price'] = 'السعر قبل الخصم يجب أن يكون رقمًا صحيحًا'; | consistent tanween ـًا |
| app/Services/ProductService.php:903 | $errors['stock_quantity'] = 'الكمية يجب أن تكون رقماً صحيحاً بين 0 و 100000'; | $errors['stock_quantity'] = 'الكمية يجب أن تكون رقمًا صحيحًا بين 0 و 100000'; | consistent tanween ـًا |
| app/Services/ProductService.php:934 | $errors[$k] = 'القيمة غير صالحة أو طويلة جداً'; | $errors[$k] = 'القيمة غير صالحة أو طويلة جدًا'; | consistent tanween ـًا |
| app/Services/PublicShopService.php:47 | 'orders_disabled_message' => $map['orders_disabled_message'] ?? 'استقبال الطلبات متوقف مؤقتاً في الوقت الحالي، نعتذر عن الإزعاج.', | 'orders_disabled_message' => $map['orders_disabled_message'] ?? 'استقبال الطلبات متوقف مؤقتًا.', | no first-person plural; consistent tanween ـًا |
| app/Services/SpecOptionService.php:79 | throw new ConflictException('تعذر إضافة الخيار الآن، أعد المحاولة.'); | throw new ConflictException('تعذّر إضافة الخيار الآن، أعد المحاولة.'); | تعذّر |
| app/Views/emails/account_deletion_cancelled.php:4 | &lt;h2 style="color: #0A1A33; margin-top: 0; font-size: 18px;">تم إلغاء طلب حذف حسابك&lt;/h2> | &lt;h2 style="color: #0A1A33; margin-top: 0; font-size: 18px;">أُلغي طلب حذف حسابك&lt;/h2> | wording |
| app/Views/emails/account_deletion_cancelled.php:5 | &lt;p>مرحباً &lt;?= esc($user_name ?? 'عميلنا العزيز') ?>،&lt;/p> | &lt;p>مرحبًا &lt;?= esc($user_name ?? 'عزيزي العميل') ?>،&lt;/p> | no first-person plural; consistent tanween ـًا |
| app/Views/emails/account_deletion_cancelled.php:6 | &lt;p>سجّلت الدخول إلى حسابك، لذلك أُلغي طلب الحذف وبقي حسابك كما هو.&lt;/p> | &lt;p>سجّلت الدخول إلى حسابك، فأُلغي طلب الحذف وبقي حسابك كما هو.&lt;/p> | wording |
| app/Views/emails/account_deletion_otp.php:4 | &lt;p>وصلنا طلب لحذف حسابك في ويكس تكنولوجي. استخدم الرمز التالي لتأكيد الطلب:&lt;/p> | &lt;p>وصل طلب لحذف حسابك في ويكس تكنولوجي. استخدم الرمز التالي لتأكيد الطلب:&lt;/p> | no first-person plural |
| app/Views/emails/account_deletion_requested.php:4 | &lt;h2 style="color: #0A1A33; margin-top: 0; font-size: 18px;">تم تسجيل طلب حذف حسابك&lt;/h2> | &lt;h2 style="color: #0A1A33; margin-top: 0; font-size: 18px;">سُجّل طلب حذف حسابك&lt;/h2> | wording |
| app/Views/emails/account_deletion_requested.php:5 | &lt;p>مرحباً &lt;?= esc($user_name ?? 'عميلنا العزيز') ?>،&lt;/p> | &lt;p>مرحبًا &lt;?= esc($user_name ?? 'عزيزي العميل') ?>،&lt;/p> | no first-person plural; consistent tanween ـًا |
| app/Views/emails/layout.php:111 | &lt;p>أُرسل هذا البريد تلقائياً، يرجى عدم الرد عليه.&lt;/p> | &lt;p>أُرسل هذا البريد تلقائيًا. لا ترد عليه.&lt;/p> | remove يرجى (direct imperative) |
| app/Views/emails/lock_warning.php:5 | &lt;p>مرحباً &lt;?= esc($user_name ?? 'عميلنا العزيز') ?>،&lt;/p> | &lt;p>مرحبًا &lt;?= esc($user_name ?? 'عزيزي العميل') ?>،&lt;/p> | no first-person plural; consistent tanween ـًا |
| app/Views/emails/lock_warning.php:6 | &lt;p>نود تذكيرك بأن فترة تثبيت السعر لطلبك رقم &lt;strong>&lt;?= esc($order_number) ?>&lt;/strong> ستنتهي خلال &lt;strong>30 دقيقة&lt;/strong> (عند &lt;?= esc($lock_expires_at) ?>).&lt;/p> | &lt;p>فترة تثبيت السعر لطلبك رقم &lt;strong>&lt;?= esc($order_number) ?>&lt;/strong> ستنتهي خلال &lt;strong>30 دقيقة&lt;/strong> (عند &lt;?= esc($lock_expires_at) ?>).&lt;/p> | no first-person plural |
| app/Views/emails/lock_warning.php:8 | &lt;p>لتجنب إلغاء الطلب وإعادة المنتجات إلى المخزون، يرجى إتمام التحويل البنكي ورفع صورة الإشعار عبر التطبيق قبل انتهاء الوقت المحدد.&lt;/p> | &lt;p>لتجنب إلغاء الطلب، أتمّ التحويل البنكي وارفع صورة الإشعار من التطبيق قبل انتهاء الوقت.&lt;/p> | remove يرجى (direct imperative) |
| app/Views/emails/order_completed.php:4 | &lt;h2 style="color: #2E7D32; margin-top: 0; font-size: 18px;">تم تسليم طلبك بنجاح&lt;/h2> | &lt;h2 style="color: #2E7D32; margin-top: 0; font-size: 18px;">سُلّم طلبك&lt;/h2> | remove "بنجاح" filler, short passive form |
| app/Views/emails/order_completed.php:5 | &lt;p>مرحباً &lt;?= esc($user_name ?? 'عميلنا العزيز') ?>،&lt;/p> | &lt;p>مرحبًا &lt;?= esc($user_name ?? 'عزيزي العميل') ?>،&lt;/p> | no first-person plural; consistent tanween ـًا |
| app/Views/emails/order_completed.php:6 | &lt;p>تم تسليم طلبك رقم &lt;strong>&lt;?= esc($order_number) ?>&lt;/strong> بنجاح. شكراً لثقتك في ويكس تكنولوجي.&lt;/p> | &lt;p>سُلّم طلبك رقم &lt;strong>&lt;?= esc($order_number) ?>&lt;/strong>. شكرًا لثقتك في ويكس تكنولوجي.&lt;/p> | remove "بنجاح" filler, short passive form; consistent tanween ـًا |
| app/Views/emails/order_completed.php:8 | &lt;p>نشكرك على اختيارك ويكس تكنولوجي. إن كان لديك استفسار عن الجهاز أو ملحقاته، تواصل معنا.&lt;/p> | &lt;p>للاستفسار عن الجهاز أو ملحقاته، تواصل مع المتجر.&lt;/p> | no first-person plural |
| app/Views/emails/order_created.php:4 | &lt;h2 style="color: #0A1A33; margin-top: 0; font-size: 18px;">تم استلام طلبك بنجاح&lt;/h2> | &lt;h2 style="color: #0A1A33; margin-top: 0; font-size: 18px;">استُلم طلبك&lt;/h2> | remove "بنجاح" filler, short passive form |
| app/Views/emails/order_created.php:5 | &lt;p>مرحباً &lt;?= esc($user_name ?? 'عميلنا العزيز') ?>،&lt;/p> | &lt;p>مرحبًا &lt;?= esc($user_name ?? 'عزيزي العميل') ?>،&lt;/p> | no first-person plural; consistent tanween ـًا |
| app/Views/emails/order_created.php:6 | &lt;p>تم استلام طلبك رقم &lt;strong>&lt;?= esc($order_number) ?>&lt;/strong> وتثبيت السعر حتى &lt;strong>&lt;?= esc($lock_expires_at) ?>&lt;/strong>.&lt;/p> | &lt;p>استُلم طلبك رقم &lt;strong>&lt;?= esc($order_number) ?>&lt;/strong>، والسعر مثبّت حتى &lt;strong>&lt;?= esc($lock_expires_at) ?>&lt;/strong>.&lt;/p> | wording |
| app/Views/emails/order_created.php:32 | &lt;p style="margin: 8px 0 0; font-size: 13px; color: #666;">يرجى كتابة رقم الطلب (&lt;?= esc($order_number) ?>) في خانة الملاحظات عند التحويل، ثم رفع صورة الإشعار من التطبيق.&lt;/p> | &lt;p style="margin: 8px 0 0; font-size: 13px; color: #666;">اكتب رقم الطلب (&lt;?= esc($order_number) ?>) في خانة الملاحظات عند التحويل، ثم ارفع صورة الإشعار من التطبيق.&lt;/p> | remove يرجى (direct imperative) |
| app/Views/emails/order_expired.php:4 | &lt;h2 style="color: #757575; margin-top: 0; font-size: 18px;">انتهاء فترة تثبيت السعر للطلب&lt;/h2> | &lt;h2 style="color: #757575; margin-top: 0; font-size: 18px;">انتهت مهلة تثبيت السعر للطلب&lt;/h2> | wording |
| app/Views/emails/order_expired.php:5 | &lt;p>مرحباً &lt;?= esc($user_name ?? 'عميلنا العزيز') ?>،&lt;/p> | &lt;p>مرحبًا &lt;?= esc($user_name ?? 'عزيزي العميل') ?>،&lt;/p> | no first-person plural; consistent tanween ـًا |
| app/Views/emails/order_expired.php:6 | &lt;p>نحيطك علماً بأن طلبك رقم &lt;strong>&lt;?= esc($order_number) ?>&lt;/strong> أصبح منتهي الصلاحية لانتهاء مهلة تثبيت السعر دون رفع إشعار التحويل.&lt;/p> | &lt;p>طلبك رقم &lt;strong>&lt;?= esc($order_number) ?>&lt;/strong> أصبح منتهي الصلاحية لانتهاء مهلة تثبيت السعر دون رفع إشعار التحويل.&lt;/p> | no first-person plural; consistent tanween ـًا |
| app/Views/emails/order_expired.php:8 | &lt;p>تمت إعادة المنتجات المحجوزة إلى المخزون. إذا كنت لا تزال ترغب في الشراء، يمكنك الدخول إلى حسابك واختيار «إعادة الطلب» للحصول على الأسعار الحالية.&lt;/p> | &lt;p>أُعيدت المنتجات المحجوزة إلى المخزون. للشراء مجددًا، ادخل إلى حسابك واختر «إعادة الطلب» لتحصل على الأسعار الحالية.&lt;/p> | short passive instead of تم |
| app/Views/emails/otp.php:4 | &lt;p>مرحباً بك في منصة ويكس تكنولوجي.&lt;/p> | &lt;p>مرحبًا بك في منصة ويكس تكنولوجي.&lt;/p> | consistent tanween ـًا |
| app/Views/emails/out_for_delivery.php:5 | &lt;p>مرحباً &lt;?= esc($user_name ?? 'عميلنا العزيز') ?>،&lt;/p> | &lt;p>مرحبًا &lt;?= esc($user_name ?? 'عزيزي العميل') ?>،&lt;/p> | no first-person plural; consistent tanween ـًا |
| app/Views/emails/out_for_delivery.php:6 | &lt;p>يسعدنا إبلاغك بأن طلبك رقم &lt;strong>&lt;?= esc($order_number) ?>&lt;/strong> في طريقه إليك الآن مع مندوب التوصيل.&lt;/p> | &lt;p>طلبك رقم &lt;strong>&lt;?= esc($order_number) ?>&lt;/strong> في طريقه إليك الآن مع مندوب التوصيل.&lt;/p> | no first-person plural |
| app/Views/emails/out_for_delivery.php:25 | &lt;p style="font-size: 13px; color: #555;">احرص على إبقاء هاتفك متاحاً لاستلام الطلب.&lt;/p> | &lt;p style="font-size: 13px; color: #555;">احرص على إبقاء هاتفك متاحًا لاستلام الطلب.&lt;/p> | consistent tanween ـًا |
| app/Views/emails/payment_accounts_changed.php:4 | &lt;h2 style="color: #17356F; margin-top: 0; font-size: 18px;">تنبيه أمني: تم تعديل بيانات الدفع البنكية&lt;/h2> | &lt;h2 style="color: #17356F; margin-top: 0; font-size: 18px;">تنبيه أمني: عُدّلت بيانات الدفع البنكية&lt;/h2> | wording |
| app/Views/emails/payment_accounts_changed.php:5 | &lt;p>مرحباً،&lt;/p> | &lt;p>مرحبًا،&lt;/p> | consistent tanween ـًا |
| app/Views/emails/payment_accounts_changed.php:6 | &lt;p>نحيطكم علماً بأنه قد تم تنفيذ إجراء إداري لتعديل بيانات حسابات الدفع البنكية في متجر ويكس تكنولوجي.&lt;/p> | &lt;p>نُفّذ إجراء إداري لتعديل بيانات حسابات الدفع البنكية في متجر ويكس تكنولوجي.&lt;/p> | no first-person plural; consistent tanween ـًا |
| app/Views/emails/payment_accounts_changed.php:32 | &lt;td class="label">معرف المشرف:&lt;/td> | &lt;td class="label">معرّف المسؤول:&lt;/td> | glossary: مسؤول |
| app/Views/emails/payment_accounts_changed.php:42 | إذا لم تكن أنت من أجرى هذا التعديل أو لم يتم بتنسيق مسبق، يرجى الدخول مباشرة إلى لوحة التحكم ومراجعة سجل العمليات وحسابات الدفع والتواصل مع المسؤول عن النظام. | إذا لم تكن أنت من أجرى هذا التعديل، ادخل فورًا إلى لوحة التحكم وراجع سجل العمليات وحسابات الدفع، ثم تواصل مع مسؤول النظام. | remove يرجى (direct imperative) |
| app/Views/emails/payment_approved.php:4 | &lt;h2 style="color: #2E7D32; margin-top: 0; font-size: 18px;">تم تأكيد دفع الطلب بنجاح&lt;/h2> | &lt;h2 style="color: #2E7D32; margin-top: 0; font-size: 18px;">أُكّد دفع الطلب&lt;/h2> | remove "بنجاح" filler, short passive form |
| app/Views/emails/payment_approved.php:5 | &lt;p>مرحباً &lt;?= esc($user_name ?? 'عميلنا العزيز') ?>،&lt;/p> | &lt;p>مرحبًا &lt;?= esc($user_name ?? 'عزيزي العميل') ?>،&lt;/p> | no first-person plural; consistent tanween ـًا |
| app/Views/emails/payment_approved.php:6 | &lt;p>يسرنا إبلاغك بأنه تمت مطابقة التحويل البنكي وتأكيد طلبك رقم &lt;strong>&lt;?= esc($order_number) ?>&lt;/strong> بنجاح.&lt;/p> | &lt;p>طُوبق التحويل البنكي وأُكّد طلبك رقم &lt;strong>&lt;?= esc($order_number) ?>&lt;/strong>.&lt;/p> | remove "بنجاح" filler, short passive form; no first-person plural; short passive instead of تم |
| app/Views/emails/payment_approved.php:8 | &lt;p>يقوم فريق المتجر حالياً بتجهيز طلبك وتغليفه للاستلام أو التوصيل.&lt;/p> | &lt;p>يجهّز فريق المتجر طلبك الآن للاستلام أو التوصيل.&lt;/p> | wording |
| app/Views/emails/payment_received.php:4 | &lt;h2 style="color: #0A1A33; margin-top: 0; font-size: 18px;">تم استلام إشعار التحويل بنجاح&lt;/h2> | &lt;h2 style="color: #0A1A33; margin-top: 0; font-size: 18px;">استُلم إشعار التحويل&lt;/h2> | remove "بنجاح" filler, short passive form |
| app/Views/emails/payment_received.php:5 | &lt;p>مرحباً &lt;?= esc($user_name ?? 'عميلنا العزيز') ?>،&lt;/p> | &lt;p>مرحبًا &lt;?= esc($user_name ?? 'عزيزي العميل') ?>،&lt;/p> | no first-person plural; consistent tanween ـًا |
| app/Views/emails/payment_received.php:6 | &lt;p>تم استلام صورة إشعار التحويل البنكي لطلبك رقم &lt;strong>&lt;?= esc($order_number) ?>&lt;/strong> وجاري الآن مراجعته وتأكيده مع كشف حساب البنك من قبل فريق المتجر.&lt;/p> | &lt;p>استُلمت صورة إشعار التحويل لطلبك رقم &lt;strong>&lt;?= esc($order_number) ?>&lt;/strong>. يراجعها فريق المتجر مع كشف حساب البنك.&lt;/p> | wording |
| app/Views/emails/payment_received.php:8 | &lt;p>سنقوم بإشعارك فور اكتمال المراجعة وتأكيد الطلب.&lt;/p> | &lt;p>سيصلك إشعار عند اكتمال المراجعة وتأكيد الطلب.&lt;/p> | no first-person plural |
| app/Views/emails/payment_rejected.php:4 | &lt;h2 style="color: #D32F2F; margin-top: 0; font-size: 18px;">تعذر تأكيد إشعار التحويل&lt;/h2> | &lt;h2 style="color: #D32F2F; margin-top: 0; font-size: 18px;">تعذّر تأكيد إشعار التحويل&lt;/h2> | تعذّر |
| app/Views/emails/payment_rejected.php:5 | &lt;p>مرحباً &lt;?= esc($user_name ?? 'عميلنا العزيز') ?>،&lt;/p> | &lt;p>مرحبًا &lt;?= esc($user_name ?? 'عزيزي العميل') ?>،&lt;/p> | no first-person plural; consistent tanween ـًا |
| app/Views/emails/payment_rejected.php:6 | &lt;p>نعتذر عن إبلاغك بأنه تعذر قبول إشعار التحويل البنكي لطلبك رقم &lt;strong>&lt;?= esc($order_number) ?>&lt;/strong>.&lt;/p> | &lt;p>تعذّر قبول إشعار التحويل لطلبك رقم &lt;strong>&lt;?= esc($order_number) ?>&lt;/strong>.&lt;/p> | no first-person plural; تعذّر |
| app/Views/emails/ready_for_pickup.php:5 | &lt;p>مرحباً &lt;?= esc($user_name ?? 'عميلنا العزيز') ?>،&lt;/p> | &lt;p>مرحبًا &lt;?= esc($user_name ?? 'عزيزي العميل') ?>،&lt;/p> | no first-person plural; consistent tanween ـًا |
| app/Views/emails/ready_for_pickup.php:6 | &lt;p>يسرنا إبلاغك بأن طلبك رقم &lt;strong>&lt;?= esc($order_number) ?>&lt;/strong> جاهز الآن للاستلام من المحل.&lt;/p> | &lt;p>طلبك رقم &lt;strong>&lt;?= esc($order_number) ?>&lt;/strong> جاهز الآن للاستلام من المحل.&lt;/p> | no first-person plural |
| app/Views/emails/ready_for_pickup.php:29 | &lt;p style="font-size: 13px; color: #555;">يرجى إبراز رقم الطلب (&lt;?= esc($order_number) ?>) لموظف المبيعات عند الحضور.&lt;/p> | &lt;p style="font-size: 13px; color: #555;">أبرز رقم الطلب (&lt;?= esc($order_number) ?>) لموظف المبيعات عند الحضور.&lt;/p> | remove يرجى (direct imperative) |
| app/Views/install/page.php:47 | &lt;div class="warn">تم تثبيت المتجر مسبقاً. احذف السطر &lt;code>INSTALL_TOKEN&lt;/code> من ملف &lt;code>.env&lt;/code> الآن ليتوقف هذا الرابط نهائياً.&lt;/div> | &lt;div class="warn">تم تثبيت المتجر مسبقًا. احذف السطر &lt;code>INSTALL_TOKEN&lt;/code> من ملف &lt;code>.env&lt;/code> الآن ليتوقف هذا الرابط نهائياً.&lt;/div> | consistent tanween ـًا |
| app/Views/install/page.php:51 | &lt;h2 class="ok">تم التثبيت بنجاح&lt;/h2> | &lt;h2 class="ok">اكتمل التثبيت&lt;/h2> | remove "بنجاح" filler, short passive form |
| app/Views/install/page.php:52 | &lt;p>حساب المدير هو &lt;code>&lt;?= $e($result['admin_email']) ?>&lt;/code>، سجّل الدخول من &lt;code>/login&lt;/code> برمز التحقق الذي يصل إلى هذا البريد.&lt;/p> | &lt;p>حساب المسؤول هو &lt;code>&lt;?= $e($result['admin_email']) ?>&lt;/code>، سجّل الدخول من &lt;code>/login&lt;/code> برمز التحقق الذي يصل إلى هذا البريد.&lt;/p> | glossary: مسؤول |
| app/Views/install/page.php:102 | &lt;h2>حساب المدير&lt;/h2> | &lt;h2>حساب المسؤول&lt;/h2> | glossary: مسؤول |
| app/Views/install/page.php:103 | &lt;p class="muted">لا توجد كلمات مرور: يدخل المدير برمز تحقق يصل إلى بريده، لذا يجب أن يكون إعداد البريد (SMTP) صحيحاً.&lt;/p> | &lt;p class="muted">لا توجد كلمات مرور: يدخل المسؤول برمز تحقق يصل إلى بريده، لذا يجب أن يكون إعداد البريد (SMTP) صحيحًا.&lt;/p> | glossary: مسؤول; consistent tanween ـًا |
| app/Views/install/page.php:106 | &lt;label for="em">بريد المدير&lt;/label> | &lt;label for="em">بريد المسؤول&lt;/label> | glossary: مسؤول |
| app/Views/install/page.php:108 | &lt;label for="nm">اسم المدير&lt;/label> | &lt;label for="nm">اسم المسؤول&lt;/label> | glossary: مسؤول |
| app/Views/install/page.php:109 | &lt;input id="nm" name="admin_name" type="text" value="مدير المتجر"> | &lt;input id="nm" name="admin_name" type="text" value="مسؤول المتجر"> | glossary: مسؤول |

## Round C: passive/first-person/yarja rewrites (lint_copy_all 83 fail -> 0)

| file:line | before | after | reason |
|---|---|---|---|
| app/Controllers/Api/V1/Admin/AnnouncementAdminController.php:81 | return $this->respondSuccess($item->toArray(), 'تم تغيير حالة تفعيل الإعلان.'); | return $this->respondSuccess($item->toArray(), 'تغيّرت حالة تفعيل الإعلان.'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/FaqAdminController.php:81 | return $this->respondSuccess($faq->toArray(), 'تم تغيير حالة تفعيل السؤال الشائع.'); | return $this->respondSuccess($faq->toArray(), 'تغيّرت حالة تفعيل السؤال الشائع.'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/FaqAdminController.php:100 | return $this->respondSuccess(null, 'تم تحديث ترتيب الأسئلة الشائعة.'); | return $this->respondSuccess(null, 'حُفظ ترتيب الأسئلة الشائعة.'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/HomeSectionAdminController.php:81 | return $this->respondSuccess($section->toArray(), 'تم تغيير حالة تفعيل قسم الصفحة الرئيسية.'); | return $this->respondSuccess($section->toArray(), 'تغيّرت حالة تفعيل قسم الصفحة الرئيسية.'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/HomeSectionAdminController.php:100 | return $this->respondSuccess(null, 'تم تحديث ترتيب أقسام الصفحة الرئيسية.'); | return $this->respondSuccess(null, 'حُفظ ترتيب أقسام الصفحة الرئيسية.'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/PageAdminController.php:82 | return $this->respondSuccess($page->toArray(), 'تم تغيير حالة تفعيل الصفحة.'); | return $this->respondSuccess($page->toArray(), 'تغيّرت حالة تفعيل الصفحة.'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/PaymentAccountAdminController.php:123 | return $this->respondSuccess(null, 'تم تحديث ترتيب حسابات الدفع.'); | return $this->respondSuccess(null, 'حُفظ ترتيب حسابات الدفع.'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/PaymentAccountAdminController.php:102 | return $this->respondSuccess($account->toArray(), 'تم تغيير حالة تفعيل حساب الدفع.'); | return $this->respondSuccess($account->toArray(), 'تغيّرت حالة تفعيل حساب الدفع.'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/ProductAdminController.php:135 | return $this->respondSuccess(AdminProductPresenter::present($product), 'تم استرجاع المنتج'); | return $this->respondSuccess(AdminProductPresenter::present($product), 'أُعيد المنتج'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/ProductImageAdminController.php:198 | return $this->respondSuccess($updated, 'تم تحديث بيانات الصورة'); | return $this->respondSuccess($updated, 'حُدّثت بيانات الصورة'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/PromotionAdminController.php:36 | return $this->respondSuccess($this->service->create($this->body()), 'تم إنشاء العرض', 201); | return $this->respondSuccess($this->service->create($this->body()), 'أُنشئ العرض', 201); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/PromotionAdminController.php:69 | return $this->respondSuccess($this->service->setImage($id, $file), 'تم رفع الصورة'); | return $this->respondSuccess($this->service->setImage($id, $file), 'رُفعت الصورة'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/PromotionAdminController.php:41 | return $this->respondSuccess($this->service->update($id, $this->body()), 'تم تحديث العرض'); | return $this->respondSuccess($this->service->update($id, $this->body()), 'حُدّث العرض'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/PromotionAdminController.php:46 | return $this->respondSuccess($this->service->toggle($id), 'تم تغيير حالة العرض'); | return $this->respondSuccess($this->service->toggle($id), 'تغيّرت حالة العرض'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/PromotionAdminController.php:51 | return $this->respondSuccess($this->service->duplicate($id), 'تم نسخ العرض، وهو متوقف حتى تفعّله', 201); | return $this->respondSuccess($this->service->duplicate($id), 'نُسخ العرض، وهو متوقف حتى تفعّله', 201); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/PromotionAdminController.php:58 | return $this->respondSuccess(null, 'تم حذف العرض'); | return $this->respondSuccess(null, 'حُذف العرض'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/PushAdminController.php:114 | return $this->respondSuccess(['cleared' => true], 'تم مسح السجل التجريبي'); | return $this->respondSuccess(['cleared' => true], 'مُسح السجل التجريبي'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/PushAdminController.php:98 | ], 'تم تحديث إعدادات الإشعارات'); | ], 'حُفظت إعدادات الإشعارات'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/RecentPurchasesAdminController.php:64 | return $this->respondSuccess(['recent_purchases_enabled' => $enabled, 'ticker_enabled' => $enabled], 'تم تحديث إعدادات شريط المشتريات.'); | return $this->respondSuccess(['recent_purchases_enabled' => $enabled, 'ticker_enabled' => $enabled], 'حُفظت إعدادات شريط المشتريات.'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/RecentPurchasesAdminController.php:39 | return $this->respondSuccess(['ticker_hidden' => $hidden], 'تم تحديث حالة ظهور الطلب في الشريط.'); | return $this->respondSuccess(['ticker_hidden' => $hidden], 'تغيّرت حالة ظهور الطلب في الشريط.'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/SpecAdminController.php:129 | return $this->respondSuccess($f, $h ? 'تم إخفاء الحقل' : 'تم إظهار الحقل'); | return $this->respondSuccess($f, $h ? 'أُخفي الحقل' : 'أُظهر الحقل'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/SpecAdminController.php:162 | return $this->respondSuccess($o, 'تم تحديث الخيار'); | return $this->respondSuccess($o, 'حُدّث الخيار'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/SpecAdminController.php:99 | return $this->respondCreated($f, 'تم إنشاء الحقل'); | return $this->respondCreated($f, 'أُنشئ الحقل'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/SpecAdminController.php:68 | return $this->respondSuccess(null, 'تم حذف النوع'); | return $this->respondSuccess(null, 'حُذف النوع'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/SpecAdminController.php:106 | return $this->respondSuccess($f, 'تم تحديث الحقل'); | return $this->respondSuccess($f, 'حُدّث الحقل'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/SpecAdminController.php:170 | return $this->respondSuccess($o, $h ? 'تم إخفاء الخيار' : 'تم إظهار الخيار'); | return $this->respondSuccess($o, $h ? 'أُخفي الخيار' : 'أُظهر الخيار'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/SpecAdminController.php:76 | return $this->respondSuccess($r, 'تم حفظ الترتيب'); | return $this->respondSuccess($r, 'حُفظ الترتيب'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/SpecAdminController.php:113 | return $this->respondSuccess(null, 'تم حذف الحقل'); | return $this->respondSuccess(null, 'حُذف الحقل'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/SpecAdminController.php:177 | return $this->respondSuccess(null, 'تم حذف الخيار'); | return $this->respondSuccess(null, 'حُذف الخيار'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/SpecAdminController.php:84 | return $this->respondSuccess($t, $h ? 'تم إخفاء النوع' : 'تم إظهار النوع'); | return $this->respondSuccess($t, $h ? 'أُخفي النوع' : 'أُظهر النوع'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/SpecAdminController.php:54 | return $this->respondCreated($t, 'تم إنشاء النوع'); | return $this->respondCreated($t, 'أُنشئ النوع'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/SpecAdminController.php:121 | return $this->respondSuccess($r, 'تم حفظ الترتيب'); | return $this->respondSuccess($r, 'حُفظ الترتيب'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/SpecAdminController.php:155 | return $this->respondSuccess($r, 'تم حفظ الترتيب'); | return $this->respondSuccess($r, 'حُفظ الترتيب'); | passive/first-person removed |
| app/Controllers/Api/V1/Admin/SpecAdminController.php:61 | return $this->respondSuccess($t, 'تم تحديث النوع'); | return $this->respondSuccess($t, 'حُدّث النوع'); | passive/first-person removed |
| app/Controllers/Api/V1/InternalController.php:56 | return $this->respondError('تم التثبيت مسبقًا. احذف INSTALL_TOKEN من ملف .env.', 410); | return $this->respondError('المتجر مثبّت مسبقًا. احذف INSTALL_TOKEN من ملف .env.', 410); | passive/first-person removed |
| app/Controllers/Api/V1/InternalController.php:38 | return $this->respondSuccess($result, $result['status'] === 'busy' ? 'تنفيذ سابق ما زال قيد التشغيل.' : 'تم تنفيذ المهام المجدولة.', $result['status'] === 'busy' ? 409 : 200); | return $this->respondSuccess($result, $result['status'] === 'busy' ? 'تنفيذ سابق ما زال قيد التشغيل.' : 'نُفّذت المهام المجدولة.', $result['status'] === 'busy' ? 409 : 200); | passive/first-person removed |
| app/Controllers/Api/V1/InternalController.php:95 | return $this->respondSuccess(['migrated' => true, 'known_migrations' => $before, 'pages' => $pages], 'تم تحديث قاعدة البيانات.'); | return $this->respondSuccess(['migrated' => true, 'known_migrations' => $before, 'pages' => $pages], 'حُدّثت قاعدة البيانات.'); | passive/first-person removed |
| app/Controllers/Api/V1/NotificationController.php:90 | return $this->respondSuccess(['marked_read' => $updatedCount], 'تم تحديد جميع الإشعارات كمقروءة'); | return $this->respondSuccess(['marked_read' => $updatedCount], 'صارت جميع الإشعارات مقروءة'); | passive/first-person removed |
| app/Controllers/Api/V1/NotificationController.php:77 | ], 'تم تحديد الإشعار كمقروء'); | ], 'صار الإشعار مقروءًا'); | passive/first-person removed |
| app/Controllers/Api/V1/NotificationController.php:98 | return $this->respondSuccess(null, 'تم حذف الإشعار'); | return $this->respondSuccess(null, 'حُذف الإشعار'); | passive/first-person removed |
| app/Controllers/Api/V1/NotificationController.php:127 | return $this->respondSuccess($this->centerPrefs($uid), 'تم حفظ الإعدادات'); | return $this->respondSuccess($this->centerPrefs($uid), 'حُفظت الإعدادات'); | passive/first-person removed |
| app/Controllers/Api/V1/OrderController.php:118 | $res = $this->respondSuccess($presented, 'تم إنشاء طلب جديد من الطلب السابق', ResponseInterface::HTTP_CREATED); | $res = $this->respondSuccess($presented, 'أُنشئ طلب جديد من الطلب السابق', ResponseInterface::HTTP_CREATED); | passive/first-person removed |
| app/Controllers/Api/V1/PaymentProofController.php:88 | $res = $this->respondSuccess($result, 'تم استلام إشعار التحويل، وهو الآن قيد المراجعة', ResponseInterface::HTTP_CREATED); | $res = $this->respondSuccess($result, 'وصل إشعار التحويل، وهو الآن قيد المراجعة', ResponseInterface::HTTP_CREATED); | passive/first-person removed |
| app/Controllers/Api/V1/PromotionController.php:38 | return $this->respondSuccess(null, 'تم التسجيل'); | return $this->respondSuccess(null, 'سُجّل الحدث'); | passive/first-person removed |
| app/Controllers/Api/V1/PushController.php:160 | return $this->respondSuccess($updated, 'تم حفظ تفضيلات الإشعارات'); | return $this->respondSuccess($updated, 'حُفظت تفضيلات الإشعارات'); | passive/first-person removed |
| app/Controllers/Api/V1/PushController.php:178 | return $this->respondSuccess(['notification_id' => $notifId], 'تم إرسال الإشعار التجريبي'); | return $this->respondSuccess(['notification_id' => $notifId], 'أُرسل الإشعار التجريبي'); | passive/first-person removed |
| app/Controllers/Api/V1/PushController.php:126 | return $this->respondSuccess(['deleted' => $deleted], 'تم إلغاء الاشتراك من هذا الجهاز'); | return $this->respondSuccess(['deleted' => $deleted], 'أُلغي الاشتراك من هذا الجهاز'); | passive/first-person removed |
| app/Controllers/Api/V1/PushController.php:103 | ], 'تم تفعيل الإشعارات لهذا الجهاز', ResponseInterface::HTTP_CREATED); | ], 'فُعّلت الإشعارات لهذا الجهاز', ResponseInterface::HTTP_CREATED); | passive/first-person removed |
| app/Database/Migrations/2026-11-28-000003_CreatePromotionsAndCompareAtPrice.php:68 | 'subtitle' => 'راسلنا على واتساب ونساعدك في إيجاد الجهاز المناسب.', | 'subtitle' => 'راسل المتجر على واتساب لتجد الجهاز المناسب.', | passive/first-person removed |
| app/Database/Migrations/2026-11-28-000003_CreatePromotionsAndCompareAtPrice.php:69 | 'cta_label' => 'راسلنا الآن', 'action_type' => 'whatsapp', 'action_value' => 'مرحبًا، أبحث عن جهاز.', | 'cta_label' => 'راسل المتجر الآن', 'action_type' => 'whatsapp', 'action_value' => 'مرحبًا، أبحث عن جهاز.', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:395 | 'note'          => 'تم اعتماد إشعار التحويل البنكي وتأكيد الطلب', | 'note'          => 'اعتُمد إشعار التحويل البنكي وصار الطلب مؤكدًا', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:268 | 'note'          => 'تم إنشاء الطلب وتثبيت السعر لمدة 4 ساعات', | 'note'          => 'أُنشئ الطلب وثُبّت السعر لمدة 4 ساعات', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:403 | 'note'          => 'تم تسليم الشحنة للمندوب محمد عثمان البدوي (+249911223344) للتوصيل', | 'note'          => 'سُلّمت الشحنة للمندوب محمد عثمان البدوي (+249911223344) للتوصيل', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:284 | 'note'          => 'تم اعتماد إشعار التحويل البنكي وتأكيد الطلب', | 'note'          => 'اعتُمد إشعار التحويل البنكي وصار الطلب مؤكدًا', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:432 | 'review_note'      => 'تم الاستلام.', | 'review_note'      => 'استلم المتجر الإشعار.', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:439 | 'note'          => 'تم إنشاء الطلب وتثبيت السعر لمدة 4 ساعات', | 'note'          => 'أُنشئ الطلب وثُبّت السعر لمدة 4 ساعات', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:312 | 'review_note'      => 'تم التحقق من الحساب.', | 'review_note'      => 'تحقّق المراجع من الحساب.', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:319 | 'note'          => 'تم إنشاء الطلب وتثبيت السعر لمدة 4 ساعات', | 'note'          => 'أُنشئ الطلب وثُبّت السعر لمدة 4 ساعات', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:455 | 'note'          => 'تم اعتماد إشعار التحويل البنكي وتأكيد الطلب', | 'note'          => 'اعتُمد إشعار التحويل البنكي وصار الطلب مؤكدًا', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:200 | 'note'          => 'تم إنشاء الطلب وتثبيت السعر لمدة 4 ساعات', | 'note'          => 'أُنشئ الطلب وثُبّت السعر لمدة 4 ساعات', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:335 | 'note'          => 'تم اعتماد إشعار التحويل البنكي وتأكيد الطلب', | 'note'          => 'اعتُمد إشعار التحويل البنكي وصار الطلب مؤكدًا', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:463 | 'note'          => 'تم تسليم الشحنة للمندوب محمد عثمان البدوي (+249911223344) للتوصيل', | 'note'          => 'سُلّمت الشحنة للمندوب محمد عثمان البدوي (+249911223344) للتوصيل', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:79 | 'notes'          => 'يرجى كتابة رقم الطلب في خانة الملاحظات عند التحويل عبر تطبيق بنكك.', | 'notes'          => 'اكتب رقم الطلب في خانة الملاحظات عند التحويل عبر تطبيق بنكك.', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:471 | 'note'          => 'تم تسليم الطلب', | 'note'          => 'سُلّم الطلب', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:88 | 'notes'          => 'يرجى إرفاق إشعار التحويل بعد إتمام العملية مباشرة.', | 'notes'          => 'أرفق إشعار التحويل بعد إتمام العملية مباشرة.', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:223 | 'customer_note'   => 'يرجى الاتصال قبل التحرك للتوصيل', | 'customer_note'   => 'اتصل قبل التحرك للتوصيل', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:234 | 'note'          => 'تم إنشاء الطلب وتثبيت السعر لمدة 4 ساعات', | 'note'          => 'أُنشئ الطلب وثُبّت السعر لمدة 4 ساعات', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:498 | 'note'          => 'تم إنشاء الطلب وتثبيت السعر لمدة 4 ساعات', | 'note'          => 'أُنشئ الطلب وثُبّت السعر لمدة 4 ساعات', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:120 | 'body'           => 'نوفر أجهزة لابتوب مستوردة بحالة ممتازة مع تثبيت السعر لطلبك عبر تطبيق بنكك.', | 'body'           => 'أجهزة لابتوب مستوردة بحالة ممتازة مع تثبيت السعر لطلبك عبر تطبيق بنكك.', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:506 | 'note'          => 'تم إلغاء الطلب: طلب العميل إلغاء الطلب لتغيير المواصفات', | 'note'          => 'أُلغي الطلب: طلب العميل إلغاء الطلب لتغيير المواصفات', | passive/first-person removed |
| app/Database/Seeds/DevSeeder.php:379 | 'note'          => 'تم إنشاء الطلب وتثبيت السعر لمدة 4 ساعات', | 'note'          => 'أُنشئ الطلب وثُبّت السعر لمدة 4 ساعات', | passive/first-person removed |
| app/Language/ar/Api.php:58 | 'order_created'            => 'تم إنشاء الطلب. حوّل المبلغ ثم ارفع إشعار التحويل.', | 'order_created'            => 'أُنشئ الطلب. حوّل المبلغ ثم ارفع إشعار التحويل.', | passive/first-person removed |
| app/Services/Installer.php:44 | throw new \App\Exceptions\ConflictException('تم التثبيت مسبقًا.'); | throw new \App\Exceptions\ConflictException('المتجر مثبّت مسبقًا.'); | passive/first-person removed |
| app/Services/OrderService.php:1280 | $eventNote = $note ?? ('تم تغيير حالة الطلب إلى: ' . OrderStateMachine::getStatusLabel($newStatus)); | $eventNote = $note ?? ('صارت حالة الطلب: ' . OrderStateMachine::getStatusLabel($newStatus)); | passive/first-person removed |
| app/Services/OrderService.php:1452 | 'note'          => 'تم تمديد تثبيت السعر لمدة ' . \App\Libraries\ArabicDuration::hours($extraHours), | 'note'          => 'مُدّد تثبيت السعر لمدة ' . \App\Libraries\ArabicDuration::hours($extraHours), | passive/first-person removed |
| app/Services/OrderService.php:624 | 'note'          => 'تم إلغاء الطلب بناءً على رغبة العميل: ' . $cancelReason, | 'note'          => 'أُلغي الطلب بطلب من العميل: ' . $cancelReason, | passive/first-person removed |
| app/Services/OrderService.php:359 | 'note'          => 'تم إنشاء الطلب وتثبيت السعر لمدة ' . \App\Libraries\ArabicDuration::hours($lockHours), | 'note'          => 'أُنشئ الطلب وثُبّت السعر لمدة ' . \App\Libraries\ArabicDuration::hours($lockHours), | passive/first-person removed |
| app/Services/PaymentProofService.php:481 | $eventNote = 'تم رفض إشعار التحويل البنكي، ونظرًا لانتهاء فترة تثبيت السعر فقد تم إلغاء الطلب وإعادة المنتجات إلى المخزون.'; | $eventNote = 'رُفض إشعار التحويل البنكي، ولانتهاء فترة تثبيت السعر أُلغي الطلب وأُعيدت المنتجات إلى المخزون.'; | passive/first-person removed |
| app/Views/install/page.php:85 | <p class="ok">تم توليد المفاتيح الناقصة وحفظها في ملف .env.</p> | <p class="ok">وُلّدت المفاتيح الناقصة وحُفظت في ملف .env.</p> | passive/first-person removed |
| app/Views/install/page.php:47 | <div class="warn">تم تثبيت المتجر مسبقًا. احذف السطر <code>INSTALL_TOKEN</code> من ملف <code>.env</code> الآن ليتوقف هذا الرابط نهائياً.</div> | <div class="warn">المتجر مثبّت مسبقًا. احذف السطر <code>INSTALL_TOKEN</code> من ملف <code>.env</code> الآن ليتوقف هذا الرابط نهائياً.</div> | passive/first-person removed |
| app/Views/emails/order_completed.php:6 | `<strong>..</strong>. شكرًا لثقتك في ويكس تكنولوجي.` | order number closes its own `<p>`; thanks sentence in a new `<p>` | orphan period after markup |
| app/Views/emails/payment_received.php:6 | `<strong>..</strong>. يراجعها فريق المتجر مع كشف حساب البنك.` | order number closes its own `<p>`; review sentence in a new `<p>` | orphan period after markup |

Notes: `orders_disabled_message` defaults in code (OrderService.php:89, PublicShopService.php:47) were already reworded in an earlier batch; the stored DB value and the migration seed (2026-11-20-000002) still contain «نعتذر» and are untouched. The promotions migration seed (2026-11-28-000003) was edited and only affects fresh installs.

## Round C: out_for_delivery label (خرج للتوصيل -> قيد التوصيل)

| file:line | before | after | reason |
|---|---|---|---|
| docs/contracts/order-statuses.json:39 | "out_for_delivery": "خرج للتوصيل" | "out_for_delivery": "قيد التوصيل" | shared strings status name |
| app/Services/OrderStateMachine.php:122 | ORDER_STATUS_OUT_FOR_DELIVERY => 'خرج للتوصيل' | => 'قيد التوصيل' | same |
| app/Views/emails/out_for_delivery.php:4 | طلبك خرج للتوصيل | طلبك قيد التوصيل | same |
| app/Config/PushTemplates.php:122 | 'طلبك خرج للتوصيل' | 'طلبك قيد التوصيل' | same |
| app/Config/PushTemplates.php:123 | طلبك رقم {$orderNumber} خرج للتوصيل. | طلبك رقم {$orderNumber} قيد التوصيل. | same |
