<?php

declare(strict_types=1);

namespace App\Libraries;

use Throwable;

/**
 * The one place that sends mail over the wire. MAIL_TRANSPORT picks the path:
 *   resend_api  Resend HTTPS API (port 443). The production default on shared hosts that block SMTP ports.
 *   smtp        CodeIgniter Email with the email.* settings in .env (local/dev, or a host that allows SMTP).
 * When MAIL_TRANSPORT is unset: resend_api if RESEND_API_KEY is set, otherwise smtp.
 * Never throws. Never logs the API key, the message body or the recipient.
 */
final class Mailer
{
    public const RESEND_URL = 'https://api.resend.com/emails';

    private static string $lastError = '';

    /** @var null|callable(array,array):array{status:int,body:string} test seam replacing only the HTTP call */
    private static $httpOverride = null;

    public static function useHttpOverride(?callable $fn): void
    {
        self::$httpOverride = $fn;
    }

    /** RESEND_API_URL (CI sandboxes only) or the Resend endpoint. */
    public static function endpoint(): string
    {
        $custom = trim((string) env('RESEND_API_URL', ''));

        return $custom !== '' ? $custom : self::RESEND_URL;
    }

    /** 'resend_api' or 'smtp'. */
    public static function transport(): string
    {
        $t = strtolower(trim((string) env('MAIL_TRANSPORT', '')));
        if ($t === 'resend_api' || $t === 'smtp') {
            return $t;
        }

        return trim((string) env('RESEND_API_KEY', '')) !== '' ? 'resend_api' : 'smtp';
    }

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

    /** Failure reason of the last send() (no subject, body, recipient or key), '' after a success. */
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
        $name = $fromName !== null && $fromName !== '' ? $fromName : (string) env('MAIL_FROM_NAME', 'Wex Technology');

        try {
            $ok = self::transport() === 'resend_api'
                ? self::sendViaResendApi($from, $name, $to, $subject, $html, $altText)
                : self::sendViaSmtp($from, $name, $to, $subject, $html, $altText);
        } catch (Throwable $e) {
            self::$lastError = 'mailer exception: ' . get_class($e);
            $ok              = false;
        }

        if (!$ok) {
            log_message('error', 'Mail send failed (transport={transport}): {reason}', [
                'transport' => self::transport(),
                'reason'    => self::$lastError,
            ]);
        }

        return $ok;
    }

    private static function sendViaResendApi(string $from, string $name, string $to, string $subject, string $html, ?string $alt): bool
    {
        $key = trim((string) env('RESEND_API_KEY', ''));
        if ($key === '') {
            self::$lastError = 'RESEND_API_KEY is not set';

            return false;
        }

        $payload = [
            'from'    => str_contains($name, '"') || $name === '' ? $from : sprintf('%s <%s>', $name, $from),
            'to'      => [$to],
            'subject' => $subject,
            'html'    => $html,
        ];
        if ($alt !== null && $alt !== '') {
            $payload['text'] = $alt;
        }
        $headers = ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json'];

        try {
            if (self::$httpOverride !== null) {
                $res = (self::$httpOverride)($payload, $headers);
            } else {
                $client   = service('curlrequest', ['timeout' => 10, 'connect_timeout' => 5, 'http_errors' => false]);
                $response = $client->post(self::endpoint(), ['headers' => $headers, 'json' => $payload]);
                $res      = ['status' => $response->getStatusCode(), 'body' => (string) $response->getBody()];
            }
        } catch (Throwable $e) {
            // timeouts and DNS/TLS errors; the exception text can carry the URL, so only the class is kept
            self::$lastError = 'resend request failed: ' . get_class($e);

            return false;
        }

        $status = (int) ($res['status'] ?? 0);
        if ($status >= 200 && $status < 300) {
            return true;
        }

        self::$lastError = sprintf('resend http %d: %s', $status, self::apiErrorText((string) ($res['body'] ?? '')));

        return false;
    }

    /** "name: message" from Resend's JSON error (or the trimmed raw text), redacted and capped. The key is never in it. */
    private static function apiErrorText(string $raw): string
    {
        $data = json_decode($raw, true);
        if (is_array($data) && (isset($data['message']) || isset($data['name']))) {
            $text = trim(((string) ($data['name'] ?? '')) . ': ' . ((string) ($data['message'] ?? '')), ': ');
        } else {
            $text = trim((string) preg_replace('/\s+/', ' ', $raw));
        }

        return mb_substr(LogRedactor::redact($text), 0, 300);
    }

    private static function sendViaSmtp(string $from, string $name, string $to, string $subject, string $html, ?string $alt): bool
    {
        $config = config('Email');
        $email  = service('email', $config, false);
        $email->setMailType('html');
        $email->setFrom($from, $name);
        $email->setTo($to);
        $email->setSubject($subject);
        $email->setMessage($html);
        if ($alt !== null && $alt !== '') {
            $email->setAltMessage($alt);
        }
        if ($email->send(false)) {
            return true;
        }

        self::$lastError = self::smtpReason($email);

        return false;
    }

    /** printDebugger() limited to CI4's own status lines: the echoed subject/body (may carry an OTP) never leaves. */
    private static function smtpReason(\CodeIgniter\Email\Email $email): string
    {
        $debug = strip_tags($email->printDebugger(['headers']));
        $lines = [];
        foreach (preg_split('/\R/', $debug) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && preg_match('/unable to|connect|smtp|refused|timed out|auth|tls|ssl|certificate/i', $line)) {
                $lines[] = $line;
            }
        }

        return $lines === [] ? 'unknown SMTP error' : LogRedactor::redact(implode(' | ', array_slice($lines, 0, 4)));
    }
}
