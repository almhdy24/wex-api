<?= $this->extend('emails/layout') ?>

<?= $this->section('content') ?>
<h2 style="color: #2E7D32; margin-top: 0; font-size: 18px;">سُلّم طلبك</h2>
<p>مرحبًا <?= esc($user_name ?? 'عزيزي العميل') ?>،</p>
<p>سُلّم طلبك رقم <strong><?= esc($order_number) ?></strong></p>
<p>شكرًا لثقتك في ويكس تكنولوجي.</p>

<p>للاستفسار عن الجهاز أو ملحقاته، تواصل مع المتجر.</p>

<table class="info-table">
    <tr>
        <td class="label">رقم الطلب:</td>
        <td class="value"><?= esc($order_number) ?></td>
    </tr>
    <tr>
        <td class="label">إجمالي القيمة:</td>
        <td class="value"><?= number_format($total_sdg) ?> ج.س</td>
    </tr>
</table>
<?= $this->endSection() ?>
