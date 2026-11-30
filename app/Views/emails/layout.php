<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= esc($title ?? 'Wex Technology') ?></title>
    <style>
        body {
            margin: 0;
            padding: 0;
            background-color: #F5F6F9;
            font-family: Tahoma, Arial, sans-serif;
            color: #1A1A1A;
            line-height: 1.6;
            direction: rtl;
            text-align: right;
        }
        .container {
            max-width: 600px;
            margin: 20px auto;
            background-color: #FFFFFF;
            border-radius: 8px;
            overflow: hidden;
            box-shadow: 0 2px 8px rgba(10, 26, 51, 0.08);
        }
        .header {
            background-color: #0A1A33;
            color: #FFFFFF;
            padding: 24px;
            text-align: center;
        }
        .header h1 {
            margin: 0;
            font-size: 22px;
            font-weight: bold;
            color: #FFFFFF;
        }
        .header .subtitle {
            margin-top: 4px;
            font-size: 13px;
            color: #00B7FF;
        }
        .content {
            padding: 30px 24px;
        }
        .footer {
            background-color: #F4F7FC;
            padding: 20px;
            text-align: center;
            font-size: 12px;
            color: #666666;
            border-top: 1px solid #E1E8F2;
        }
        .footer p {
            margin: 4px 0;
        }
        .btn {
            display: inline-block;
            background-color: #17356F;
            color: #FFFFFF !important;
            text-decoration: none;
            padding: 12px 28px;
            border-radius: 6px;
            font-weight: bold;
            font-size: 14px;
            margin: 15px 0;
        }
        .code-box {
            background-color: #F5F6F9;
            border: 2px dashed #17356F;
            border-radius: 8px;
            padding: 16px;
            text-align: center;
            font-size: 32px;
            font-weight: bold;
            letter-spacing: 8px;
            color: #0A1A33;
            margin: 20px 0;
        }
        .info-table {
            width: 100%;
            border-collapse: collapse;
            margin: 16px 0;
        }
        .info-table td {
            padding: 10px;
            border-bottom: 1px solid #F5F6F9;
            font-size: 14px;
        }
        .info-table .label {
            color: #555555;
            width: 40%;
        }
        .info-table .value {
            font-weight: bold;
            color: #0A1A33;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>ويكس تكنولوجي</h1>
            <?php if (!empty($shop_address)): ?><div class="subtitle"><?= esc($shop_address) ?></div><?php endif; ?>
        </div>
        <div class="content">
            <?= $this->renderSection('content') ?: ($content ?? '') ?>
        </div>
        <div class="footer">
            <p>ويكس تكنولوجي (Wex Technology)</p>
            <p>أُرسل هذا البريد تلقائياً، يرجى عدم الرد عليه.</p>
            <?php $unsub = \App\Libraries\Mailer::unsubscribeAddress(); if ($unsub !== ''): ?><p>لإيقاف استلام الرسائل اكتب إلى <span dir="ltr"><?= esc($unsub) ?></span></p><?php endif; ?>
        </div>
    </div>
</body>
</html>
