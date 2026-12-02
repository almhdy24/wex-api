<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Enums\ClientPlatform;

/**
 * Everything that may reach the error_events table passes through here. Allow-list thinking: a value is kept
 * only when it has a harmless shape, otherwise it is replaced. Never stores query strings, tokens, emails,
 * phones, IPs, JWTs, IBANs or long hex.
 */
final class ErrorEventSanitizer
{
    public const MASK = '[x]';

    /** Path relative to the API: no scheme/host/query, no api/v1 prefix; secret-looking segments become [x]. */
    public static function path(string $rawPath): string
    {
        $path = (string) strtok($rawPath, '?#'); // drop any query/fragment first
        $path = preg_replace('#^/?(index\.php/)?(api/v1/?)?#', '', ltrim($path, '/')) ?? '';
        $out  = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '') {
                continue;
            }
            $out[] = self::segment(rawurldecode($seg));
            if (count($out) >= 12) {
                break;
            }
        }

        return substr(implode('/', $out), 0, 255);
    }

    private static function segment(string $s): string
    {
        if (preg_match('/\A[A-Za-z0-9_-]{1,60}\z/', $s) !== 1) {
            return self::MASK; // dots, @, %, spaces, unicode, too long
        }
        if (preg_match('/\A\d{1,9}\z/', $s) === 1) {
            return $s; // numeric id (10+ digits could be a phone number)
        }
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $s) === 1) {
            return $s; // uuid
        }
        if (preg_match('/\A\d+\z/', $s) === 1 || preg_match('/\A[0-9a-fA-F]{16,}\z/', $s) === 1 || str_starts_with($s, 'eyJ') || strlen($s) >= 32) {
            return self::MASK;
        }
        // Token-like: long, no dash/underscore, letters and digits mixed (slugs and order numbers contain dashes).
        if (strlen($s) >= 20 && !str_contains($s, '-') && !str_contains($s, '_') && preg_match('/\d/', $s) === 1 && preg_match('/[A-Za-z]/', $s) === 1) {
            return self::MASK;
        }

        return $s;
    }

    /** Exception/response message, redacted and capped at 200 chars. */
    public static function message(string $text): string
    {
        $rules = [
            '#https?://\S+#i'                                      => '[url]',
            '/\b(password|passwd|pwd|secret|token|authorization|api[_-]?key|otp|code)\b\s*[=:]\s*\S+/i' => '$1=[x]',
            '/\b[A-Z]{2}\d{2}[A-Z0-9]{10,30}\b/'                   => '[iban]',
            '/\b\d{1,3}(?:\.\d{1,3}){3}\b/'                        => '[ip]',
            '/(?<![0-9A-Fa-f])(?:[0-9A-Fa-f]{0,4}:){2,7}[0-9A-Fa-f]{0,4}(?![0-9A-Fa-f])/' => '[ip]',
            '/\b[0-9a-fA-F]{16,}\b/'                               => '[hex]',
        ];
        foreach ($rules as $re => $to) {
            $text = preg_replace($re, $to, $text) ?? $text;
        }
        $text = LogRedactor::redact($text); // bearer, jwt, email, numbers/phones, quoted values, tokens
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return mb_substr(trim($text), 0, 200);
    }

    public static function appVersion(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '' || preg_match('/\A[0-9A-Za-z._+-]+\z/', $raw) !== 1) {
            return null;
        }

        return substr($raw, 0, 20);
    }

    public static function platform(string $xPlatform, string $xClient = ''): ClientPlatform
    {
        $p = ClientPlatform::fromHeader($xPlatform);

        return $p !== ClientPlatform::Unknown ? $p : ClientPlatform::fromHeader($xClient);
    }

    /** HMAC-SHA256(ip, app key), first 16 hex. Lets the admin tell "same device" without ever storing the IP. */
    public static function ipHash(string $ip): string
    {
        $key = (string) (env('encryption.key') ?: env('JWT_SECRET', ''));

        return substr(hash_hmac('sha256', $ip, $key !== '' ? $key : 'wex-no-key'), 0, 16);
    }
}
