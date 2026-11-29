<?php
declare(strict_types=1);

// Plain PHP assertions (no framework boot): php tests/error_contract_check.php
// Section A characterizes the legacy error envelope; section B covers the v1 contract
// (added with the ErrorBody library).
require __DIR__ . '/../app/Libraries/ApiResponse.php';
require __DIR__ . '/../app/Libraries/SpecSchema.php';

use App\Libraries\ApiResponse;
use App\Libraries\SpecSchema;

$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    if (!$ok) {
        $fail++;
    }
}

// ---- A. legacy envelope (clients read message + errors; must keep working)
$legacy = ApiResponse::format(false, 'msg', null, ['price' => ['x']], null);
check('legacy keys', array_keys($legacy) === ['success', 'message', 'data', 'errors', 'meta']);
check('legacy success false', $legacy['success'] === false);
check('legacy errors map', $legacy['errors'] === ['price' => ['x']]);

// ---- A2. isVisible with an array parent value (phase0: latent Array-to-string 500)
$rm = new ReflectionMethod(SpecSchema::class, 'isVisible');
$field = ['when' => ['field' => 'cpu_family', 'in' => ['intel']]];
$warned = false;
set_error_handler(function () use (&$warned) {
    $warned = true;
    return true;
});
$r = $rm->invoke(null, $field, ['cpu_family' => ['intel']], null);
restore_error_handler();
check('isVisible array parent hidden, no warning', $r === false && $warned === false);
check('isVisible scalar parent visible', $rm->invoke(null, $field, ['cpu_family' => 'intel'], null) === true);

echo $fail === 0 ? "OK\n" : "FAILED: $fail\n";
exit($fail === 0 ? 0 : 1);
