<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Customers only ever see the final price in SDG. Text that staff type and the customer then reads (timeline notes,
 * proof review notes, cancellation reasons, notification bodies) may not name the reference currency or the rate.
 */
final class ReferenceCurrencyWords
{
    private const PATTERN = '/\b(?:AED|USD)\b|dirhams?\b|exchange\s+rate|درهم|دراهم|دولار|(?:سعر|معدل)\s+الصرف/iu';

    public static function find(string $text): ?string
    {
        return preg_match(self::PATTERN, $text, $m) === 1 ? $m[0] : null;
    }

    /** Field error message, or null when the text is clean. */
    public static function check(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return null;
        }

        return self::find($text) === null ? null : lang('Notify.referenceCurrencyText');
    }
}
