<?= $this->extend('emails/layout') ?>

<?= $this->section('content') ?>
<h2 style="color: #0A1A33; margin-top: 0; font-size: 18px;">تم تسجيل طلب حذف حسابك</h2>
<p>مرحباً <?= esc($user_name ?? 'عميلنا العزيز') ?>،</p>
<p>سُجّل طلب حذف حسابك في ويكس تكنولوجي. سيُحذف الحساب نهائياً بتاريخ <strong><?= esc($scheduled_date ?? '') ?></strong>.</p>
<p>لإلغاء الطلب، سجّل الدخول إلى حسابك قبل هذا التاريخ.</p>
<p style="font-size: 13px; color: #777777;">إذا لم تطلب ذلك، سجّل الدخول الآن لإلغاء الطلب.</p>
<?= $this->endSection() ?>
