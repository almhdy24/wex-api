<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\ErrorCode;

/** 409 IDEMPOTENCY_KEY_REUSED: same key, different request body. */
class IdempotencyKeyReusedException extends ConflictException
{
    protected ?ErrorCode $errorCode = ErrorCode::IdempotencyKeyReused;

    public function __construct()
    {
        parent::__construct(lang('Api.idempotency_key_reused'));
    }
}
