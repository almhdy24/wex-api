<?php

declare(strict_types=1);

/**
 * One-off converter: ../wex-web/src/content/policies/<slug>.json (structured blocks, ar + en) -> the plain-text page
 * format (docs/PAGES-FORMAT.md) -> app/Libraries/data/policy_pages.json, the seed content of the 8 store pages.
 * The output is committed; production never reads the web repo. Usage: php tools/build_policy_pages.php
 */
$src  = dirname(__DIR__, 2) . '/wex-web/src/content/policies';
$dest = dirname(__DIR__) . '/app/Libraries/data/policy_pages.json';

$tx = static fn (array $t, string $l): string => trim((string) ($t[$l] ?? ''));

/** @param list<array<string,mixed>> $blocks */
function blocks(array $blocks, string $l): array
{
    $out = [];
    foreach ($blocks as $b) {
        if (isset($b['gate'])) {
            continue; // appDeletion is false: the in-app deletion sentence stays out
        }
        if (isset($b['p'])) {
            $out[] = trim($b['p'][$l]);
        } elseif (isset($b['list'])) {
            $out[] = implode("\n", array_map(static fn (array $i): string => '- ' . trim($i[$l]), $b['list']));
        } elseif (isset($b['priceLock'])) {
            $out[] = $l === 'en'
                ? 'After you confirm the order the price is locked for {{lock_hours}} so you can transfer the amount and upload the receipt.'
                : 'بعد تأكيد الطلب يُثبَّت السعر لمدة {{lock_hours}} لتحويل المبلغ ورفع إشعار التحويل.';
        } elseif (isset($b['contact'])) {
            $out[] = $l === 'en'
                ? "- Address: {{shop_address}}\n- Phone: {{shop_phone}}\n- WhatsApp: {{shop_whatsapp}}"
                : "- العنوان: {{shop_address}}\n- الهاتف: {{shop_phone}}\n- واتساب: {{shop_whatsapp}}";
        }
    }

    return $out;
}

function body(array $j, string $l): string
{
    $parts = [];
    if (isset($j['intro'][$l])) {
        $parts[] = trim($j['intro'][$l]);
    }
    foreach ($j['sections'] ?? [] as $s) {
        $parts[] = '## ' . trim($s['heading'][$l]);
        array_push($parts, ...blocks($s['blocks'] ?? [], $l));
    }
    foreach ($j['faq'] ?? [] as $g) {
        $parts[] = '## ' . trim($g['title'][$l]);
        foreach ($g['items'] as $i) {
            $parts[] = '### ' . trim($i['q'][$l]);
            $parts[] = trim($i['a'][$l]);
        }
    }

    return implode("\n\n", $parts);
}

$pages = [];
foreach (['privacy', 'terms', 'returns', 'delivery', 'contact', 'faq', 'delete-account'] as $slug) {
    $j = json_decode((string) file_get_contents("$src/$slug.json"), true, 512, JSON_THROW_ON_ERROR);
    $b = ['ar' => body($j, 'ar'), 'en' => body($j, 'en')];
    if ($slug === 'delete-account') {
        $b['ar'] .= "\n\n{{delete_account_form}}";
        $b['en'] .= "\n\n{{delete_account_form}}";
    }
    $pages[$slug] = ['title' => ['ar' => $tx($j['title'], 'ar'), 'en' => $tx($j['title'], 'en')], 'body' => $b];
}
$pages['about'] = [
    'title' => ['ar' => 'عن {{brand}}', 'en' => null],
    'body'  => [
        'ar' => "{{brand}} متجر لأجهزة اللابتوب ومستلزمات الحواسيب.\n\n## الجهة المالكة\n\n{{legal_entity}}.\n\n## تواصل معنا\n\n- العنوان: {{shop_address}}\n- الهاتف: {{shop_phone}}\n- البريد الإلكتروني: {{contact_email}}\n- ساعات العمل: {{working_hours}}",
        'en' => null,
    ],
];
// {{brand}} is not allowed in a title: write the shop name in the title text itself
$pages['about']['title']['ar'] = 'عن ويكس تكنولوجي';

file_put_contents($dest, json_encode($pages, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo "wrote $dest (" . count($pages) . " pages)\n";
foreach ($pages as $s => $p) {
    echo str_pad($s, 16), mb_strlen($p['body']['ar']), ' / ', mb_strlen((string) $p['body']['en']), "\n";
}
