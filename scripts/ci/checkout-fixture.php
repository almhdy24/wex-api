<?php

declare(strict_types=1);

// This fixture belongs exclusively to the disposable capacity job.
if (PHP_SAPI !== 'cli' || getenv('GITHUB_ACTIONS') !== 'true' || getenv('WEX_CAPACITY') !== 'fixture-only') {
    exit(2);
}

$db = new PDO('mysql:host=127.0.0.1;dbname=wex_capacity;charset=utf8mb4', 'wex', 'fixture-only', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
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
