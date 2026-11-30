<?php

declare(strict_types=1);

namespace App\Enums;

/** Where an account is in the deletion life cycle (derived from users.deletion_* / purged_at). */
enum AccountDeletionStatus: string
{
    case Active  = 'active';
    case Pending = 'pending_deletion';
    case Purged  = 'purged';

    public static function of(?string $requestedAt, ?string $purgedAt): self
    {
        if ($purgedAt !== null && $purgedAt !== '') {
            return self::Purged;
        }

        return ($requestedAt !== null && $requestedAt !== '') ? self::Pending : self::Active;
    }
}
