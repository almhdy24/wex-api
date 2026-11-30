<?php

declare(strict_types=1);

namespace App\Validation\Store;

use App\Models\UserModel;

/**
 * Validation of the `reviewer_account` setting {enabled, email, code} written through PATCH /admin/settings.
 * The code is stored only as a password hash; omitting `code` keeps the stored one.
 */
final class ReviewerAccountRequest
{
    /**
     * @return array{0:?string,1:?string} [JSON to store, error message]
     */
    public static function check(mixed $v, ?string $currentJson): array
    {
        if (!is_array($v)) {
            return [null, lang('Store.rev_shape')];
        }
        $cur = $currentJson !== null ? (json_decode($currentJson, true) ?: []) : [];
        $enabled = array_key_exists('enabled', $v) ? $v['enabled'] : ($cur['enabled'] ?? false);
        if (!is_bool($enabled)) {
            return [null, lang('Store.rev_shape')];
        }
        $email = strtolower(trim((string) ($v['email'] ?? ($cur['email'] ?? ''))));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return [null, lang('Store.rev_email')];
        }
        $hash = (string) ($cur['code_hash'] ?? '');
        if (array_key_exists('code', $v) && $v['code'] !== null && $v['code'] !== '') {
            $code = $v['code'];
            if (!is_string($code) || preg_match('/\A[A-Za-z0-9._-]{10,64}\z/', $code) !== 1) {
                return [null, lang('Store.rev_code')];
            }
            $hash = password_hash($code, PASSWORD_DEFAULT);
        }
        if ($enabled && ($email === '' || $hash === '')) {
            return [null, lang('Store.rev_incomplete')];
        }
        // Never a staff or admin identity: the reviewer must be (or become) a plain customer.
        if ($email !== '') {
            $u = (new UserModel())->where('email', $email)->first();
            if ($u && $u->role !== 'customer') {
                return [null, lang('Store.rev_not_customer')];
            }
        }

        return [json_encode(['enabled' => $enabled, 'email' => $email, 'code_hash' => $hash], JSON_UNESCAPED_UNICODE), null];
    }
}
