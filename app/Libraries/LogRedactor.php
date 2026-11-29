<?php

declare(strict_types=1);

namespace App\Libraries;

/** Strips personal data and secrets from exception text before it reaches the logs. */
final class LogRedactor
{
    public static function redact(string $text): string
    {
        $rules = [
            '/\bBearer\s+[A-Za-z0-9._~+\/\-]+=*/i'                => 'Bearer [token]',
            '/\beyJ[A-Za-z0-9_\-]*\.[A-Za-z0-9_\-]*(\.[A-Za-z0-9_\-]*)?/' => '[jwt]',
            '/=\s*\([^)]*\)/'                                    => '=([v])',
            '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/' => '[email]',
            '/\+?\d[\d\s\-]{7,}\d/'                              => '[number]',
            '/\b[A-Fa-f0-9]{24,}\b/'                             => '[hex]',
            '/[A-Za-z0-9+\/_\-]{32,}={0,2}/'                     => '[token]',
            "/'[^']*'/"                                          => "'[v]'",
            '/"[^"]*"/'                                          => '"[v]"',
        ];
        foreach ($rules as $re => $to) {
            $text = preg_replace($re, $to, $text) ?? $text;
        }

        return mb_substr($text, 0, 500);
    }
}
