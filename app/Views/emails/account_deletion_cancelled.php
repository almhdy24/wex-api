<?= $this->extend('emails/layout') ?>

<?= $this->section('content') ?>
<h2 style="color: #0A1A33; margin-top: 0; font-size: 18px;">تم إلغاء طلب حذف حسابك</h2>
<p>مرحباً <?= esc($user_name ?? 'عميلنا العزيز') ?>،</p>
<p>سجّلت الدخول إلى حسابك، لذلك أُلغي طلب الحذف وبقي حسابك كما هو.</p>
<p style="font-size: 13px; color: #777777;">إذا لم تسجّل الدخول بنفسك، تواصل مع المتجر.</p>
<?= $this->endSection() ?>
