<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\ErrorCode;

/** The verification mail could not be handed to the mail provider (HTTP 503, safe Arabic message). */
final class MailUnavailableException extends ApiException
{
    protected ?ErrorCode $errorCode = ErrorCode::MailUnavailable;

    public function __construct()
    {
        parent::__construct(lang('Api.mail_unavailable'), 503);
    }
}
