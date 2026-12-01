<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AccountDataModel;

/**
 * Permanent removal of an account's personal data.
 *
 * - purgeUser(): defers while an order is confirmed/ready/out for delivery, cancels unpaid orders through OrderService first, then one atomic transaction (claimed with a conditional UPDATE so two runners never both purge);
 *   uploaded receipts are unlinked before the commit, a missing file counts as removed.
 * - Orders stay as anonymised accounting records; after `order_retention_days` they are reduced to totals.
 * - purgeDue(): the cron/spark batch for accounts past their grace period; idempotent and chunked.
 */
class AccountPurgeService
{
    public const DEFAULT_RETENTION_DAYS = 1825; // owner-confirmed 2026-12-01 (5 years); equals the policy value, pending the accountant

    public function __construct(
        protected ?AccountDataModel $data = null,
        protected ?SettingService $settings = null,
    ) {
        $this->data     ??= new AccountDataModel();
        $this->settings ??= new SettingService();
    }

    public function retentionDays(): int
    {
        $v = filter_var($this->settings->get('order_retention_days', null), FILTER_VALIDATE_INT);

        return ($v !== false && $v >= 30) ? $v : self::DEFAULT_RETENTION_DAYS;
    }

    /** @return bool true when this call purged the account, false when there was nothing to do */
    public function purgeUser(int $userId): bool
    {
        $user = $this->data->findUser($userId);
        if ($user === null || !empty($user['purged_at'])) {
            return false;
        }
        // Orders that are paid or being fulfilled keep their address/phone until the shop finished them:
        // defer (the next cron run retries once they are completed or cancelled).
        if ($this->data->orderNumbersByStatus($userId, ['confirmed', 'ready_for_pickup', 'out_for_delivery']) !== []) {
            log_message('notice', 'accounts:purge deferred for user {id}: open fulfilment orders', ['id' => $userId]);

            return false;
        }
        // Unpaid orders are cancelled properly first: stock back on the shelf, coupon use released, proofs closed.
        $orders = new OrderService();
        foreach ($this->data->orderNumbersByStatus($userId, ['pending_payment', 'payment_review']) as $no) {
            try {
                $orders->updateOrderStatus($no, 'cancelled', $userId, 'إلغاء تلقائي بسبب حذف الحساب', ['cancelled_reason' => 'account_deleted']);
            } catch (\App\Exceptions\ConflictException) {
                // status moved meanwhile (expired/cancelled): re-check below
            }
        }
        if ($this->data->orderNumbersByStatus($userId, ['pending_payment', 'payment_review', 'confirmed', 'ready_for_pickup', 'out_for_delivery']) !== []) {
            return false;
        }

        $now   = gmdate('Y-m-d H:i:s');
        $email = (string) $user['email'];
        $email = str_ends_with($email, AccountDataModel::ANON_EMAIL_DOMAIN) ? null : $email;

        $this->data->begin();
        try {
            if (!$this->data->claimPurge($userId, $now)) {
                $this->data->rollback();

                return false;
            }
            $orderIds = $this->data->orderIds($userId);
            $files    = $this->data->proofFiles($orderIds);

            $this->data->deletePersonalRows($userId, $email, $orderIds);
            $anonymised = $this->data->anonymizeOrders($userId, $now);
            $this->data->scrubAudit($userId, $email);
            $this->data->finishUser($userId, $now, $anonymised > 0);

            $this->data->commit();
            // Files go AFTER the commit (SEC-11): a failed commit must not leave rows pointing at deleted files.
            // A missing/undeletable file is logged; the DB rows are already gone, so it cannot block the purge.
            foreach ($files as $rel) {
                try {
                    $this->removeUpload($rel);
                } catch (\Throwable $e) {
                    log_message('warning', 'accounts:purge could not delete an upload after commit');
                }
            }
        } catch (\Throwable $e) {
            $this->data->rollback();
            throw $e;
        }

        if ($email !== null) {
            $this->scrubMailLogs($email);
        }
        (new AuditLogService())->log(null, 'account_purged', 'user', $userId, ['orders_anonymized' => $anonymised]);

        return true;
    }

    /**
     * @return array{purged:int, orders_reduced:int, busy:bool}
     */
    public function purgeDue(int $limit = 25): array
    {
        $lock = fopen(WRITEPATH . 'account-purge.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return ['purged' => 0, 'orders_reduced' => 0, 'busy' => true];
        }
        try {
            $purged = 0;
            foreach ($this->data->dueUserIds(gmdate('Y-m-d H:i:s'), max(1, $limit)) as $id) {
                try {
                    $purged += $this->purgeUser($id) ? 1 : 0;
                } catch (\Throwable $e) {
                    log_message('error', 'accounts:purge failed for user {id}: {msg}', ['id' => $id, 'msg' => $e->getMessage()]);
                }
            }

            return ['purged' => $purged, 'orders_reduced' => $this->reduceExpiredOrders(200), 'busy' => false];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Second step: anonymised orders older than the retention period keep totals only. */
    public function reduceExpiredOrders(int $limit = 200): int
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - $this->retentionDays() * 86400);

        return $this->data->reduceOrders($cutoff, gmdate('Y-m-d H:i:s'), max(1, $limit));
    }

    /** Deletes a stored upload; only paths that resolve inside writable/uploads are ever touched. */
    protected function removeUpload(string $relative): void
    {
        $root = realpath(WRITEPATH . 'uploads');
        $abs  = realpath(WRITEPATH . ltrim($relative, '/'));
        if ($root === false || $abs === false) {
            return; // already gone
        }
        if (!str_starts_with($abs, $root . DIRECTORY_SEPARATOR) || !is_file($abs)) {
            log_message('warning', 'accounts:purge refused to delete a file outside uploads');

            return;
        }
        if (!@unlink($abs)) {
            throw new \RuntimeException('could not delete an uploaded file'); // rolls the purge back; the next run retries
        }
    }

    /** Removes dev/log-driver mail files addressed to the purged email (plain-text copies of mails). */
    protected function scrubMailLogs(string $email): void
    {
        $needle = "\nTo: " . $email . "\n";
        foreach (array_slice(glob(WRITEPATH . 'logs/emails/email_*.log') ?: [], 0, 5000) as $file) {
            $head = (string) @file_get_contents($file, false, null, 0, 600);
            if (str_contains($head, $needle)) {
                @unlink($file);
            }
        }
    }
}
