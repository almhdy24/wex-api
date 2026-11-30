<?php
$content = '
<h2 style="color: #0A1A33; margin-top: 0; font-size: 18px;">تأكيد حذف الحساب</h2>
<p>وصلنا طلب لحذف حسابك في ويكس تكنولوجي. استخدم الرمز التالي لتأكيد الطلب:</p>

<div class="code-box">' . esc($code) . '</div>

<p style="font-size: 13px; color: #555555;">
الرمز صالح لمدة <strong>10 دقائق</strong> فقط، وللاستخدام لمرة واحدة.
</p>
<p style="font-size: 13px; color: #777777;">
إذا لم تطلب حذف الحساب فتجاهل هذه الرسالة، ولن يتغير شيء في حسابك.
</p>
';

echo view('emails/layout', [
    'title'   => 'تأكيد حذف الحساب - ويكس تكنولوجي',
    'content' => $content,
]);
