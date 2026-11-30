<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Removes secrets and masks bank numbers in audit `details` (an array tree). Pure and idempotent.
 * Applied when an entry is written (nothing sensitive is ever stored) and again when entries are read
 * (rows written before this existed are scrubbed on the way out and by `php spark audit:redact`).
 */
final class AuditRedactor
{
    public const MASK = '[redacted]';

    private const SECRET_KEY = '/secret|code|token|password|key|hash/i';
    private const BANK_KEY   = '/account_number|account_no|iban|card_number/i';

    /**
     * @param array<mixed> $details
     * @return array<mixed>
     */
    public static function redact(array $details): array
    {
        $out = [];
        foreach ($details as $k => $v) {
            $key = is_string($k) ? $k : '';
            if ($key === 'reviewer_account') {
                $out[$k] = self::reviewer($v);
            } elseif ($key !== '' && preg_match(self::SECRET_KEY, $key) === 1) {
                $out[$k] = $v === null || $v === '' ? $v : self::MASK;
            } elseif ($key !== '' && preg_match(self::BANK_KEY, $key) === 1) {
                $out[$k] = is_scalar($v) ? self::maskNumber((string) $v) : $v;
            } elseif ($key !== '' && stripos($key, 'bank_account') !== false && is_scalar($v) && preg_match('/\d{6,}/', (string) $v) === 1) {
                $out[$k] = self::maskNumber((string) $v);
            } elseif (is_array($v)) {
                $out[$k] = self::redact($v);
            } else {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /** Whether redact() would change the tree (used by the scrub command to skip clean rows). */
    public static function isClean(array $details): bool
    {
        return self::redact($details) === $details;
    }

    public static function maskNumber(string $n): string
    {
        $digits = preg_replace('/\D/', '', $n) ?? '';
        if ($n === '' || $digits === '') {
            return $n === '' ? '' : '****';
        }

        return '****' . substr($digits, -4);
    }

    /** The reviewer account keeps only enabled + email; the code and its hash never appear. */
    private static function reviewer(mixed $v): mixed
    {
        if (is_string($v)) {
            $v = json_decode($v, true);
        }
        if (!is_array($v)) {
            return $v === null ? null : self::MASK;
        }

        return ['enabled' => (bool) ($v['enabled'] ?? false), 'email' => (string) ($v['email'] ?? '')];
    }
}
