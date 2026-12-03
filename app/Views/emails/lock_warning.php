<?= $this->extend('emails/layout') ?>

<?= $this->section('content') ?>
<h2 style="color: #D32F2F; margin-top: 0; font-size: 18px;">يقترب انتهاء تثبيت السعر</h2>
<p>مرحبًا <?= esc($user_name ?? 'عزيزي العميل') ?>،</p>
<p>فترة تثبيت السعر لطلبك رقم <strong><?= esc($order_number) ?></strong> ستنتهي خلال <strong>30 دقيقة</strong> (عند <?= esc($lock_expires_at) ?>).</p>

<p>لتجنب إلغاء الطلب، أتمّ التحويل البنكي وارفع صورة الإشعار من التطبيق قبل انتهاء الوقت.</p>

<table class="info-table">
    <tr>
        <td class="label">رقم الطلب:</td>
        <td class="value"><?= esc($order_number) ?></td>
    </tr>
    <tr>
        <td class="label">المبلغ المطلوب:</td>
        <td class="value" style="color: #17356F; font-weight: bold;"><?= number_format($total_sdg) ?> ج.س</td>
    </tr>
    <tr>
        <td class="label">رقم حساب بنكك:</td>
        <td class="value" style="font-size: 16px;"><?= esc($bank_account_number ?? '') ?></td>
    </tr>
</table>
<?= $this->endSection() ?>
