<?php

declare(strict_types=1);

namespace App\Libraries;

use Throwable;

/**
 * The one place that sends mail over the wire (Resend SMTP by default, configured through email.* in .env).
 * Never throws: returns true/false and keeps a message-body-free reason for the last failure.
 */
final class Mailer
{
    private static string $lastError = '';

    /** MAIL_FROM, else MAIL_FROM_EMAIL, else noreply@<site host>, else ''. */
    public static function from(): string
    {
        $configured = trim((string) env('MAIL_FROM', ''));

        return $configured !== '' ? $configured : SiteIdentity::fromEmail();
    }

    /** unsubscribe@<domain of the From address>, or '' when the domain is unknown. */
    public static function unsubscribeAddress(): string
    {
        $from = self::from();
        $at   = strrpos($from, '@');
        $host = $at === false ? '' : strtolower(trim(substr($from, $at + 1)));

        return $host === '' ? '' : 'unsubscribe@' . $host;
    }

    /** Failure reason of the last send() (no subject, body or recipient), '' after a success. */
    public static function lastError(): string
    {
        return self::$lastError;
    }

    public static function send(string $to, string $subject, string $html, ?string $fromName = null, ?string $altText = null): bool
    {
        self::$lastError = '';

        $from = self::from();
        if ($from === '') {
            self::$lastError = 'MAIL_FROM is not set';
            log_message('error', 'Mail not sent: MAIL_FROM is not set.');

            return false;
        }

        $config = config('Email');

        try {
            $email = service('email', $config, false);
            $email->setMailType('html');
            $email->setFrom($from, $fromName !== null && $fromName !== '' ? $fromName : (string) env('MAIL_FROM_NAME', 'Wex Technology'));
            $email->setTo($to);
            $email->setSubject($subject);
            $email->setMessage($html);
            if ($altText !== null && $altText !== '') {
                $email->setAltMessage($altText);
            }

            if ($email->send(false)) {
                return true;
            }

            self::$lastError = self::reason($email);
        } catch (Throwable $e) {
            self::$lastError = 'mailer exception: ' . get_class($e);
        }

        log_message('error', 'Mail send failed (protocol={protocol}, host={host}): {reason}', [
            'protocol' => (string) $config->protocol,
            'host'     => (string) $config->SMTPHost,
            'reason'   => self::$lastError,
        ]);

        return false;
    }

    /**
     * printDebugger() output limited to CI4's own status lines. The echoed message (subject and body,
     * which can carry a one-time code) and the recipient never reach the logs.
     */
    private static function reason(\CodeIgniter\Email\Email $email): string
    {
        $debug = strip_tags($email->printDebugger(['headers']));
        $lines = [];
        foreach (preg_split('/\R/', $debug) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && preg_match('/unable to|connect|smtp|refused|timed out|auth|tls|ssl|certificate|domain|verif/i', $line)) {
                $lines[] = $line;
            }
        }

        return $lines === [] ? 'unknown SMTP error' : LogRedactor::redact(implode(' | ', array_slice($lines, 0, 4)));
    }
}
