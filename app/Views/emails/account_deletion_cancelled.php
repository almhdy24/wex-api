<?= $this->extend('emails/layout') ?>

<?= $this->section('content') ?>
<h2 style="color: #0A1A33; margin-top: 0; font-size: 18px;">أُلغي طلب حذف حسابك</h2>
<p>مرحبًا <?= esc($user_name ?? 'عزيزي العميل') ?>،</p>
<p>سجّلت الدخول إلى حسابك، فأُلغي طلب الحذف وبقي حسابك كما هو.</p>
<p style="font-size: 13px; color: #777777;">إذا لم تسجّل الدخول بنفسك، تواصل مع المتجر.</p>
<?= $this->endSection() ?>
