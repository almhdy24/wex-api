<?php
// Plain PHP characterization checks (no framework boot): php tests/order_logic_check.php
require __DIR__ . '/../vendor/autoload.php';
spl_autoload_register(static function (string $c): void {
    foreach (['App\\' => __DIR__ . '/../app/', 'Config\\' => __DIR__ . '/../app/Config/'] as $ns => $dir) {
        if (str_starts_with($c, $ns)) {
            $f = $dir . str_replace('\\', '/', substr($c, strlen($ns))) . '.php';
            if (is_file($f)) {
                require $f;
            }
        }
    }
});

use App\Exceptions\ConflictException;
use App\Services\OrderStateMachine as M;
use Config\Wex;

$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    if (!$ok) {
        $fail++;
    }
}

$all = [
    Wex::ORDER_STATUS_PENDING_PAYMENT, Wex::ORDER_STATUS_PAYMENT_REVIEW, Wex::ORDER_STATUS_CONFIRMED,
    Wex::ORDER_STATUS_READY_FOR_PICKUP, Wex::ORDER_STATUS_OUT_FOR_DELIVERY, Wex::ORDER_STATUS_COMPLETED,
    Wex::ORDER_STATUS_CANCELLED, Wex::ORDER_STATUS_EXPIRED,
];

// Terminal states have no way out.
foreach ([Wex::ORDER_STATUS_COMPLETED, Wex::ORDER_STATUS_CANCELLED, Wex::ORDER_STATUS_EXPIRED] as $t) {
    foreach ($all as $to) {
        check("terminal {$t} -> {$to} is illegal", !M::canTransition($t, $to));
    }
}

// Happy path.
$path = [Wex::ORDER_STATUS_PENDING_PAYMENT, Wex::ORDER_STATUS_PAYMENT_REVIEW, Wex::ORDER_STATUS_CONFIRMED, Wex::ORDER_STATUS_READY_FOR_PICKUP, Wex::ORDER_STATUS_COMPLETED];
for ($i = 0; $i < count($path) - 1; $i++) {
    check("path {$path[$i]} -> {$path[$i + 1]}", M::canTransition($path[$i], $path[$i + 1]));
}
check('rejected proof returns to pending', M::canTransition(Wex::ORDER_STATUS_PAYMENT_REVIEW, Wex::ORDER_STATUS_PENDING_PAYMENT));
check('cannot skip review', !M::canTransition(Wex::ORDER_STATUS_PENDING_PAYMENT, Wex::ORDER_STATUS_CONFIRMED));
check('cannot go backwards from confirmed', !M::canTransition(Wex::ORDER_STATUS_CONFIRMED, Wex::ORDER_STATUS_PENDING_PAYMENT));
check('delivery path', M::canTransition(Wex::ORDER_STATUS_CONFIRMED, Wex::ORDER_STATUS_OUT_FOR_DELIVERY) && M::canTransition(Wex::ORDER_STATUS_OUT_FOR_DELIVERY, Wex::ORDER_STATUS_COMPLETED));

// Illegal transitions throw with an Arabic message.
try {
    M::assertCanTransition(Wex::ORDER_STATUS_COMPLETED, Wex::ORDER_STATUS_PENDING_PAYMENT);
    check('illegal transition throws', false);
} catch (ConflictException $e) {
    check('illegal transition throws ConflictException', true);
    check('illegal transition message is Arabic', (bool) preg_match('/\p{Arabic}/u', $e->getMessage()));
}

// Delivery-type guard.
foreach ([[Wex::DELIVERY_TYPE_PICKUP, Wex::ORDER_STATUS_OUT_FOR_DELIVERY], [Wex::DELIVERY_TYPE_DELIVERY, Wex::ORDER_STATUS_READY_FOR_PICKUP]] as [$dt, $st]) {
    try {
        M::assertMatchesDeliveryType($dt, $st);
        check("{$dt} cannot be {$st}", false);
    } catch (ConflictException $e) {
        check("{$dt} cannot be {$st}", true);
    }
}
M::assertMatchesDeliveryType(Wex::DELIVERY_TYPE_PICKUP, Wex::ORDER_STATUS_READY_FOR_PICKUP);
M::assertMatchesDeliveryType(Wex::DELIVERY_TYPE_DELIVERY, Wex::ORDER_STATUS_OUT_FOR_DELIVERY);
check('matching delivery types pass', true);

// Stock is released only when moving to cancelled/expired from a holding state.
foreach ([Wex::ORDER_STATUS_PENDING_PAYMENT, Wex::ORDER_STATUS_PAYMENT_REVIEW, Wex::ORDER_STATUS_CONFIRMED, Wex::ORDER_STATUS_READY_FOR_PICKUP, Wex::ORDER_STATUS_OUT_FOR_DELIVERY] as $from) {
    check("restore stock {$from} -> cancelled", M::shouldRestoreStock($from, Wex::ORDER_STATUS_CANCELLED));
    check("restore stock {$from} -> expired", M::shouldRestoreStock($from, Wex::ORDER_STATUS_EXPIRED));
    check("no restore {$from} -> completed", !M::shouldRestoreStock($from, Wex::ORDER_STATUS_COMPLETED));
}
check('no restore for terminal source', !M::shouldRestoreStock(Wex::ORDER_STATUS_COMPLETED, Wex::ORDER_STATUS_CANCELLED));

// Every status has a label (no raw status leaks to users).
foreach ($all as $s) {
    check("label for {$s}", M::getStatusLabel($s) !== $s && (bool) preg_match('/\p{Arabic}/u', M::getStatusLabel($s)));
}

// ---- Money (characterization of PricingService pure methods; no DB) ----
$pricing = (new ReflectionClass(\App\Services\PricingService::class))->newInstanceWithoutConstructor();
check('roundSdg rounds to the NEAREST step (down)', $pricing->roundSdg(1234, 100) === 1200);
check('roundSdg half rounds up', $pricing->roundSdg(1250, 100) === 1300);
check('roundSdg a positive amount is never below one step', $pricing->roundSdg(30, 100) === 100);
check('roundSdg exact multiple unchanged', $pricing->roundSdg(1300, 100) === 1300);
check('roundSdg step 1 is identity', $pricing->roundSdg(1234, 1) === 1234);
check('convertAedToSdg rate * aed then round up', $pricing->convertAedToSdg(1000, 1475, 100) === 1475000);
check('convertAedToSdg rounds up odd rate', $pricing->convertAedToSdg(3, 333, 100) === 1000);
$item = $pricing->calculateOrderItemPrices(1000, 1475, 2, 100);
check('item line total = unit * qty', $item['line_total_sdg'] === 2 * $item['unit_price_sdg'] && $item['line_total_aed'] === 2000);
$t = $pricing->calculateOrderTotals(2000, 1475, 3, 0, 100, 2950000);
check('discount is floored percent of subtotal', $t['discount_sdg'] === 88500);
check('total = subtotal - discount rounded up to step', $t['total_sdg'] === 2861500);
$t2 = $pricing->calculateOrderTotals(1000, 1475, 3, 5000, 100, 1475000);
check('delivery fee added after discount', $t2['total_sdg'] === (int) (ceil((1475000 - 44250 + 5000) / 100) * 100));
check('negative delivery fee clamps to 0', $pricing->calculateOrderTotals(1000, 1475, 0, -500, 100, 1475000)['delivery_fee_sdg'] === 0);
check('zero discount percent gives zero discount', $pricing->calculateOrderTotals(1000, 1475, 0, 0, 100, 1475000)['discount_sdg'] === 0);
check('totals never negative', $pricing->calculateOrderTotals(0, 1475, 100, 0, 100, 0)['total_sdg'] === 0);

echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
