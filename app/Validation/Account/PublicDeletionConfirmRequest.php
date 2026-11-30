<?php

declare(strict_types=1);

namespace App\Validation\Account;

use App\Validation\Store\StoreRequest;

/** POST /account/deletion-request/confirm {email, code} */
final class PublicDeletionConfirmRequest extends StoreRequest
{
    protected function rules(array $body, bool $partial): array
    {
        $email = isset($body['email']) && is_string($body['email']) ? strtolower(trim($body['email'])) : '';
        if ($email === '' || strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->errors['email'] = lang('Account.email_invalid');
        }
        $code = isset($body['code']) && is_scalar($body['code']) ? trim((string) $body['code']) : '';
        if (preg_match('/\A\d{6}\z/', $code) !== 1) {
            $this->errors['code'] = lang('Account.code_invalid');
        }

        return ['email' => $email, 'code' => $code];
    }
}
