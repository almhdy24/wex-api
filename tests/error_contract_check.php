<?php
declare(strict_types=1);

// Plain PHP assertions (no framework boot): php tests/error_contract_check.php
// Section A characterizes the legacy error envelope; section B covers the v1 contract
// (added with the ErrorBody library).
require __DIR__ . '/../app/Libraries/ApiResponse.php';
require __DIR__ . '/../app/Libraries/SpecSchema.php';
require __DIR__ . '/../app/Enums/ErrorCode.php';
require __DIR__ . '/../app/Libraries/ErrorBody.php';
require __DIR__ . '/../app/Libraries/RequestId.php';
require __DIR__ . '/../app/Libraries/SchemaDrift.php';
require __DIR__ . '/../app/Libraries/LogRedactor.php';

use App\Libraries\ApiResponse;
use App\Libraries\SpecSchema;
use App\Enums\ErrorCode;
use App\Libraries\ErrorBody;
use App\Libraries\RequestId;
use App\Libraries\SchemaDrift;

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

// ---- B. v1 contract
foreach ([400 => 'BAD_REQUEST', 401 => 'UNAUTHORIZED', 403 => 'FORBIDDEN', 404 => 'NOT_FOUND', 409 => 'CONFLICT',
          413 => 'PAYLOAD_TOO_LARGE', 422 => 'VALIDATION_FAILED', 429 => 'RATE_LIMITED', 500 => 'SERVER_ERROR', 503 => 'SERVER_ERROR'] as $st => $c) {
    check("status $st -> $c", ErrorCode::fromStatus($st)->value === $c);
}
$b = ErrorBody::build(ErrorCode::ValidationFailed, 'رسالة', ['price' => 'مطلوب', 'name' => ['a', 'b']], 'rid-12345678');
check('body keeps legacy keys', array_keys($b) === ['success', 'message', 'data', 'errors', 'meta', 'error']);
check('body legacy errors untouched', $b['errors'] === ['price' => 'مطلوب', 'name' => ['a', 'b']]);
check('error.code', $b['error']['code'] === 'VALIDATION_FAILED');
check('error.fields lists', $b['error']['fields'] === ['price' => ['مطلوب'], 'name' => ['a', 'b']]);
check('error.request_id', $b['error']['request_id'] === 'rid-12345678');
check('error.message equals message', $b['error']['message'] === $b['message']);
$e = ErrorBody::build(ErrorCode::ServerError, 'x', null, 'rid-12345678');
check('empty fields serialises as {}', json_encode($e['error']['fields']) === '{}');
check('every code has message key', count(array_filter(array_map(fn ($c) => $c->messageKey(), ErrorCode::cases()))) === count(ErrorCode::cases()));

RequestId::reset();
$id = RequestId::current();
check('request id generated 32 hex', preg_match('/^[0-9a-f]{32}$/', $id) === 1);
check('request id stable within request', RequestId::current() === $id);
check('sanitize accepts 32-hex id (lowercased)', RequestId::sanitize('A09BFD583C9C764B40736CFA157F2357') === 'a09bfd583c9c764b40736cfa157f2357');
check('sanitize rejects the old loose shape', RequestId::sanitize('abc-1234_XYZ.9') === null);
check('sanitize rejects header injection', RequestId::sanitize("abc\r\nX: y12345") === null);
check('sanitize rejects short', RequestId::sanitize('abc') === null);

check('drift sqlite', SchemaDrift::missingColumn(new PDOException('no such column: spec_data')) === 'spec_data');
check('drift mysql', SchemaDrift::missingColumn(new PDOException("Unknown column 'is_draft' in 'field list'")) === 'is_draft');
check('drift via previous', SchemaDrift::missingColumn(new RuntimeException('x', 0, new PDOException('table products has no column named subcategory'))) === 'subcategory');
check('drift ignores non-db exceptions', SchemaDrift::missingColumn(new RuntimeException('no such column: a')) === null);
check('sanitize rejects trailing newline', RequestId::sanitize("abcdefgh1\n") === null);
check('sanitize rejects trailing crlf', RequestId::sanitize("abcdefgh1\r\n") === null);
check('405/415 own codes', ErrorCode::fromStatus(405)->value === 'METHOD_NOT_ALLOWED' && ErrorCode::fromStatus(415)->value === 'UNSUPPORTED_MEDIA_TYPE');
check('drift ignores others', SchemaDrift::missingColumn(new RuntimeException('Duplicate entry')) === null);

$red = \App\Libraries\LogRedactor::redact("SELECT * FROM users WHERE email = 'a@b.com' AND phone='0912345678' token abcdef0123456789abcdef0123456789");
check('redactor strips values', !str_contains($red, 'a@b.com') && !str_contains($red, '0912345678') && !str_contains($red, 'abcdef0123'));

echo $fail === 0 ? "OK\n" : "FAILED: $fail\n";
exit($fail === 0 ? 0 : 1);
