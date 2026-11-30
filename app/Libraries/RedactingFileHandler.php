<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Log\Handlers\FileHandler;

/**
 * SEC-06: every log line passes through here, including the framework's own exception logging that runs
 * before our exception handler. Secrets and personal data never reach writable/logs.
 */
class RedactingFileHandler extends FileHandler
{
    public function handle($level, $message): bool
    {
        return parent::handle($level, self::scrub((string) $message));
    }

    public static function scrub(string $line): string
    {
        // SQL text carries bound values (emails, phones, codes): mask quoted literals fully.
        if (preg_match('/\b(SELECT|INSERT|UPDATE|DELETE)\b.*\b(FROM|INTO|SET|WHERE)\b/is', $line)) {
            $line = preg_replace(["/'[^']*'/", '/"[^"]*"/'], ["'[v]'", '"[v]"'], $line) ?? $line;
        }
        $rules = [
            '/\bBearer\s+[A-Za-z0-9._~+\/\-]+=*/i'                         => 'Bearer [token]',
            '/\beyJ[A-Za-z0-9_\-]*\.[A-Za-z0-9_\-]*(\.[A-Za-z0-9_\-]*)?/' => '[jwt]',
            '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/'           => '[email]',
            '/(?<![\w.])\+?\d[\d\s\-]{8,}\d(?![\w.])/'                    => '[number]',
        ];
        foreach ($rules as $re => $to) {
            $line = preg_replace($re, $to, $line) ?? $line;
        }

        return $line;
    }
}
