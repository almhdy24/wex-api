<?php
// php tests/staff_activity_check.php — plain PHP, no framework.
require __DIR__ . '/../app/Libraries/StaffActivity.php';
use App\Libraries\StaffActivity;
$fail = 0;
function check(string $n, bool $ok): void { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $n . "\n"; if (!$ok) { $fail++; } }
$a = StaffActivity::describe('order_created', null, 'WEX-1');
check('order_created -> order', $a && $a['kind'] === 'order' && $a['title'] === 'طلب جديد' && str_contains($a['body'], 'WEX-1'));
$b = StaffActivity::describe('status_changed', 'payment_review', 'WEX-2');
check('review -> payment', $b && $b['kind'] === 'payment');
check('other status change ignored', StaffActivity::describe('status_changed', 'confirmed', 'WEX-3') === null);
check('unknown event ignored', StaffActivity::describe('lock_extended', null, 'WEX-4') === null);
check('expired -> order', (StaffActivity::describe('order_expired', 'expired', 'WEX-5')['kind'] ?? '') === 'order');
echo $fail === 0 ? "ALL OK\n" : "FAILED $fail\n";
exit($fail === 0 ? 0 : 1);
