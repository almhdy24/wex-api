<?php

declare(strict_types=1);

namespace App\Services;

/**
 * SEC-08: bounded retention for operational tables that would otherwise grow and hold personal data forever.
 * Windows are fixed here (days); each pass is chunked and idempotent. Runs from cron (retention:sweep, daily)
 * and from `php spark retention:sweep`.
 */
class RetentionService
{
    public const WINDOWS = [
        'refresh_tokens_days'     => 30,  // after expiry/revocation
        'otp_codes_days'          => 2,
        'email_outbox_days'       => 30,  // sent or failed rows
        'push_outbox_days'        => 30,  // sent or failed rows
        'push_subscriptions_days' => 90,  // inactive subscriptions
        'notifications_days'      => 180, // read notifications
        'audit_ip_days'           => 90,  // the IP address is dropped, the entry stays
        'mail_log_files_days'     => 7,
    ];

    /** @return array<string,int> rows/files affected per area */
    public function sweep(int $chunk = 2000): array
    {
        $db  = \Config\Database::connect();
        $w   = self::WINDOWS;
        $cut = static fn (int $days): string => gmdate('Y-m-d H:i:s', time() - $days * 86400);
        $out = [];

        $count = static function (string $label, \Closure $q) use ($db, &$out): void {
            $q();
            $out[$label] = max(0, $db->affectedRows());
        };

        $count('refresh_tokens', fn () => $db->table('refresh_tokens')->groupStart()
            ->where('expires_at <', $cut($w['refresh_tokens_days']))->orGroupStart()->where('revoked_at IS NOT NULL')->where('revoked_at <', $cut($w['refresh_tokens_days']))->groupEnd()
            ->groupEnd()->delete());
        $count('otp_codes', fn () => $db->table('otp_codes')->where('created_at <', $cut($w['otp_codes_days']))->delete());
        $count('email_outbox', fn () => $db->table('email_outbox')->whereIn('status', ['sent', 'failed'])->where('created_at <', $cut($w['email_outbox_days']))->delete());
        $count('push_outbox', fn () => $db->table('push_outbox')->whereIn('status', ['sent', 'failed'])->where('created_at <', $cut($w['push_outbox_days']))->delete());
        $count('push_subscriptions', fn () => $db->table('push_subscriptions')->where('is_active', 0)->where('updated_at <', $cut($w['push_subscriptions_days']))->delete());
        $count('notifications', fn () => $db->table('notifications')->where('read_at IS NOT NULL')->where('created_at <', $cut($w['notifications_days']))->delete());
        $count('audit_ip', fn () => $db->table('audit_logs')->where('ip IS NOT NULL')->where('created_at <', $cut($w['audit_ip_days']))->update(['ip' => null]));
        $out['mail_log_files'] = MailService::purgeLogFiles($w['mail_log_files_days'] * 86400);

        return $out;
    }
}
