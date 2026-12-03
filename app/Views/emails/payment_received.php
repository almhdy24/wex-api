<?= $this->extend('emails/layout') ?>

<?= $this->section('content') ?>
<h2 style="color: #0A1A33; margin-top: 0; font-size: 18px;">استُلم إشعار التحويل</h2>
<p>مرحبًا <?= esc($user_name ?? 'عزيزي العميل') ?>،</p>
<p>استُلمت صورة إشعار التحويل لطلبك رقم <strong><?= esc($order_number) ?></strong></p>
<p>يراجعها فريق المتجر مع كشف حساب البنك.</p>

<p>سيصلك إشعار عند اكتمال المراجعة وتأكيد الطلب.</p>

<table class="info-table">
    <tr>
        <td class="label">رقم الطلب:</td>
        <td class="value"><?= esc($order_number) ?></td>
    </tr>
    <tr>
        <td class="label">الحالة الحالية:</td>
        <td class="value" style="color: #E65100;">قيد المراجعة</td>
    </tr>
</table>
<?= $this->endSection() ?>
