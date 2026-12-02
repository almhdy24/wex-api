<?php

declare(strict_types=1);

namespace App\Libraries;

/** Plain-Arabic hint for the admin by exception class (first) and HTTP status. Wording: app/Language/ar/ErrorLookup.php. */
final class ErrorHint
{
    public static function for(int $status, ?string $exceptionClass = null): string
    {
        $key = match (true) {
            $exceptionClass === 'DatabaseException' => 'hint_database',
            $exceptionClass === 'MailUnavailableException' => 'hint_mail',
            $status === 401 => 'hint_401',
            $status === 403 => 'hint_403',
            $status === 404, $status === 422 => 'hint_4xx',
            $status === 409 => 'hint_409',
            $status === 429 => 'hint_429',
            $status === 503 => 'hint_503',
            $status >= 500  => 'hint_5xx',
            default         => 'hint_other',
        };

        return lang('ErrorLookup.' . $key);
    }
}
