<?php

declare(strict_types=1);

namespace App\Validation\Account;

use App\Validation\Store\StoreRequest;

/** DELETE /account/request-deletion {code} (fresh emailed code) or {id_token} (fresh Google sign-in). */
final class ReauthRequest extends StoreRequest
{
    protected function rules(array $body, bool $partial): array
    {
        $code  = isset($body['code']) && is_scalar($body['code']) ? trim((string) $body['code']) : '';
        $token = isset($body['id_token']) && is_string($body['id_token']) ? trim($body['id_token']) : '';

        if ($code === '' && $token === '') {
            $this->errors['code'] = lang('Account.reauth_required');
        } elseif ($code !== '' && preg_match('/\A\d{6}\z/', $code) !== 1) {
            $this->errors['code'] = lang('Account.code_invalid');
        } elseif ($token !== '' && strlen($token) > 4096) {
            $this->errors['id_token'] = lang('Api.google_auth_failed');
        }

        return ['code' => $code !== '' ? $code : null, 'id_token' => $token !== '' ? $token : null];
    }
}
