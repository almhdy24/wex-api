<?php

declare(strict_types=1);

// This fixture belongs exclusively to the disposable capacity job.
if (PHP_SAPI !== 'cli' || getenv('GITHUB_ACTIONS') !== 'true' || getenv('WEX_CAPACITY') !== 'fixture-only') {
    exit(2);
}

$db = new PDO('mysql:host=127.0.0.1;dbname=wex_capacity;charset=utf8mb4', 'wex', 'fixture-only', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
if (($argv[1] ?? '') === 'saturate') {
    // The first handle above plus nine idle ones fill this disposable user's quota.
    $held = [$db];
    while (count($held) < 10) {
        $held[] = new PDO('mysql:host=127.0.0.1;dbname=wex_capacity', 'wex', 'fixture-only');
    }
    $check = static function (string $path, ?array $post = null): array {
        $context = stream_context_create(['http' => [
            'method' => $post ? 'POST' : 'GET',
            'header' => "Content-Type: application/json\r\nAccept: application/json",
            'content' => $post ? json_encode($post) : '',
            'timeout' => 5,
            'follow_location' => 0,
            'ignore_errors' => true,
        ]]);
        $stream = fopen('http://127.0.0.1:8181/api/v1/' . $path, 'r', false, $context);
        $responseHeaders = stream_get_meta_data($stream)['wrapper_data'];
        $body = stream_get_contents($stream);
        fclose($stream);
        $response = json_decode((string) $body, true, 512, JSON_THROW_ON_ERROR);
        $headers = array_change_key_case(array_column(array_map(
            static fn ($line) => explode(': ', $line, 2), array_slice($responseHeaders, 1)
        ), 1, 0));
        return [
            'status' => (int) explode(' ', $responseHeaders[0])[1],
            'code' => $response['error']['code'] ?? null,
            'retry' => $headers['retry-after'] ?? null,
            'stale' => $headers['x-catalog-stale'] ?? null,
            'cache' => $headers['cache-control'] ?? null,
            'items' => count($response['data'] ?? []),
        ];
    };
    echo json_encode([
        'held' => count($held),
        'warm' => $check('products?per_page=12'),
        'grace' => $check('products?per_page=17'),
        'cold' => $check('products?per_page=19'),
        'quote' => $check('cart/quote', ['items' => [['product_id' => 1, 'quantity' => 1]], 'delivery_type' => 'pickup']),
    ], JSON_THROW_ON_ERROR);
    exit;
}
$ids = $db->query('SELECT id FROM products WHERE is_active=1 AND deleted_at IS NULL ORDER BY id LIMIT 3')
    ->fetchAll(PDO::FETCH_COLUMN);
if (count($ids) !== 3) {
    throw new RuntimeException('Missing fixture products');
}
if (($argv[1] ?? '') === 'prepare') {
    $db->beginTransaction();
    $insert = $db->prepare("INSERT INTO users (name, email, role, is_active, email_verified_at, email_notifications, created_at, updated_at)
        VALUES ('CI shopper', ?, 'customer', 1, UTC_TIMESTAMP(), 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    for ($i = 1; $i <= 4; $i++) {
        $insert->execute(["shopper{$i}@example.test"]);
    }
    $insert->execute(['staff@example.test']);
    $db->exec("UPDATE users SET role='staff' WHERE email='staff@example.test'");
    $db->exec("UPDATE settings SET value='0911000000' WHERE `key`='shop_whatsapp'");
    $stock = $db->prepare('UPDATE products SET stock_quantity=? WHERE id=?');
    foreach ([1, 5, 30] as $index => $quantity) {
        $stock->execute([$quantity, $ids[$index]]);
    }
    $db->commit();
} elseif (($argv[1] ?? '') !== 'read') {
    exit(2);
}
$rows = $db->query("SELECT id, slug, stock_quantity FROM products WHERE is_active=1 AND deleted_at IS NULL ORDER BY id LIMIT 3")
    ->fetchAll(PDO::FETCH_ASSOC);
$orders = $db->query("SELECT idempotency_key, total_sdg FROM orders WHERE idempotency_key LIKE 'ci-capacity-%'")
    ->fetchAll(PDO::FETCH_ASSOC);
echo json_encode(['products' => $rows, 'orders' => $orders], JSON_THROW_ON_ERROR);
