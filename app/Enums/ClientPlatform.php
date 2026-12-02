<?php

declare(strict_types=1);

namespace App\Enums;

/** Client surface sent in the X-Platform header (X-Client is read as a fallback). */
enum ClientPlatform: string
{
    case Android = 'android';
    case Ios     = 'ios';
    case Web     = 'web';
    case Admin   = 'admin';
    case Unknown = 'unknown';

    /** Anything that is not exactly one of the known values (case-insensitive) is Unknown; the raw header is never stored. */
    public static function fromHeader(string $value): self
    {
        return self::tryFrom(strtolower(trim($value))) ?? self::Unknown;
    }
}
