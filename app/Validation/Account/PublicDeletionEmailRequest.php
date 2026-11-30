<?php

declare(strict_types=1);

namespace App\Validation\Account;

use App\Validation\Store\StoreRequest;

/** POST /account/deletion-request {email} */
final class PublicDeletionEmailRequest extends StoreRequest
{
    protected function rules(array $body, bool $partial): array
    {
        $email = isset($body['email']) && is_string($body['email']) ? strtolower(trim($body['email'])) : '';
        if ($email === '' || strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->errors['email'] = lang('Account.email_invalid');
        }

        return ['email' => $email];
    }
}
