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
        'mail_log_files_days'     => 7,  // docs/HOSTING-LIMITS.md rule 4
        'log_files_days'          => 14, // writable/logs/log-*.log
        'cache_files_hours'       => 2,  // writable/cache, run at most hourly
    ];

    /** Max rows deleted per table and tick (HelioHost: bounded batches; the backlog drains over several ticks). */
    private const CHUNK = 500;

    /** @return array<string,int> rows/files affected per area */
    public function sweep(int $chunk = self::CHUNK): array
    {
        $db  = \Config\Database::connect();
        $w   = self::WINDOWS;
        $cut = static fn (int $days): string => gmdate('Y-m-d H:i:s', time() - $days * 86400);
        $out = [];

        // Deletes at most $chunk matching rows per call (ids first, then DELETE ... IN), never an unbounded DELETE.
        $del = function (string $label, string $table, \Closure $where) use ($db, $chunk, &$out): void {
            $q = $db->table($table)->select('id');
            $where($q);
            $ids = array_map(static fn (array $r): int => (int) $r['id'], $q->limit($chunk)->get()->getResultArray());
            $out[$label] = 0;
            if ($ids !== []) {
                $db->table($table)->whereIn('id', $ids)->delete();
                $out[$label] = max(0, $db->affectedRows());
            }
        };

        $del('refresh_tokens', 'refresh_tokens', fn ($q) => $q->groupStart()
            ->where('expires_at <', $cut($w['refresh_tokens_days']))->orGroupStart()->where('revoked_at IS NOT NULL')->where('revoked_at <', $cut($w['refresh_tokens_days']))->groupEnd()
            ->groupEnd());
        $del('otp_codes', 'otp_codes', fn ($q) => $q->where('created_at <', $cut($w['otp_codes_days'])));
        $del('email_outbox', 'email_outbox', fn ($q) => $q->whereIn('status', ['sent', 'failed', 'skipped_disabled', 'skipped_quota'])->where('created_at <', $cut($w['email_outbox_days'])));
        $del('push_outbox', 'push_outbox', fn ($q) => $q->whereIn('status', ['sent', 'failed'])->where('created_at <', $cut($w['push_outbox_days'])));
        $del('push_subscriptions', 'push_subscriptions', fn ($q) => $q->where('is_active', 0)->where('updated_at <', $cut($w['push_subscriptions_days'])));
        $del('notifications', 'notifications', fn ($q) => $q->where('read_at IS NOT NULL')->where('created_at <', $cut($w['notifications_days'])));

        $out['admin_idempotency'] = $db->tableExists('admin_idempotency_keys') ? (new \App\Models\AdminIdempotencyKeyModel())->purgeExpired(gmdate('Y-m-d H:i:s'), $chunk) : 0;
        $out['email_usage'] = $db->tableExists('email_usage') ? (new \App\Models\EmailUsageModel())->purgeBefore(gmdate('Y-m-d', time() - 14 * 86400)) : 0;

        $ids = array_map(static fn (array $r): int => (int) $r['id'], $db->table('audit_logs')->select('id')->where('ip IS NOT NULL')
            ->where('created_at <', $cut($w['audit_ip_days']))->limit($chunk)->get()->getResultArray());
        $out['audit_ip'] = 0;
        if ($ids !== []) {
            $db->table('audit_logs')->whereIn('id', $ids)->update(['ip' => null]);
            $out['audit_ip'] = max(0, $db->affectedRows());
        }

        $out['media_purged']   = $db->tableExists('media_assets') ? (new MediaService())->purgeTrashed(20) : 0;
        $out['mail_log_files'] = MailService::purgeLogFiles($w['mail_log_files_days'] * 86400, $chunk);
        $out['log_files']      = self::purgeFiles(WRITEPATH . 'logs', 'log-*.log', $w['log_files_days'] * 86400, $chunk);

        return $out;
    }

    /** Hourly cache purge (own cron task): old files in writable/cache; index.html and dotfiles stay. */
    public function purgeCache(int $limit = self::CHUNK): int
    {
        return self::purgeFiles(WRITEPATH . 'cache', '*', self::WINDOWS['cache_files_hours'] * 3600, $limit);
    }

    public static function purgeFiles(string $dir, string $pattern, int $maxAgeSeconds, int $limit): int
    {
        $n = 0;
        foreach (array_slice(glob($dir . '/' . $pattern) ?: [], 0, 5000) as $f) {
            if ($n >= $limit) {
                break;
            }
            $base = basename($f);
            if (!is_file($f) || $base === 'index.html' || $base[0] === '.') {
                continue;
            }
            if (@filemtime($f) !== false && filemtime($f) < time() - $maxAgeSeconds && @unlink($f)) {
                $n++;
            }
        }

        return $n;
    }
}
