<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Database\BaseConnection;

/**
 * Data access for account deletion and data rights: everything that holds personal data of one user.
 * No table of its own; all statements go through the query builder (bound parameters only).
 * Transaction control stays with the caller (AccountPurgeService).
 */
class AccountDataModel
{
    public const ANON_EMAIL_DOMAIN = '@deleted.invalid';

    public function __construct(protected ?BaseConnection $db = null)
    {
        $this->db ??= \Config\Database::connect();
    }

    public function begin(): void
    {
        $this->db->transBegin();
    }

    public function commit(): void
    {
        $this->db->transCommit();
    }

    public function rollback(): void
    {
        $this->db->transRollback();
    }

    /** @return array<string,mixed>|null includes soft-deleted rows */
    public function findUser(int $id): ?array
    {
        return $this->db->table('users')->where('id', $id)->get()->getRowArray();
    }

    /** @return list<int> accounts whose grace period is over and that are not purged yet */
    public function dueUserIds(string $nowUtc, int $limit): array
    {
        $rows = $this->db->table('users')->select('id')
            ->where('purged_at IS NULL')
            ->where('deletion_scheduled_at IS NOT NULL')
            ->where('deletion_scheduled_at <=', $nowUtc)
            ->orderBy('deletion_scheduled_at', 'ASC')->orderBy('id', 'ASC')
            ->limit($limit)->get()->getResultArray();

        return array_map(static fn (array $r): int => (int) $r['id'], $rows);
    }

    /** Atomic claim: only one runner wins (UPDATE takes the write lock). */
    public function claimPurge(int $userId, string $nowUtc): bool
    {
        $this->db->table('users')->where('id', $userId)->where('purged_at IS NULL')->update(['purged_at' => $nowUtc]);

        return $this->db->affectedRows() === 1;
    }

    /** @return list<int> */
    public function orderIds(int $userId): array
    {
        $rows = $this->db->table('orders')->select('id')->where('user_id', $userId)->get()->getResultArray();

        return array_map(static fn (array $r): int => (int) $r['id'], $rows);
    }

    /**
     * @param list<string> $statuses
     * @return list<string> order numbers of the user's orders in any of the statuses
     */
    public function orderNumbersByStatus(int $userId, array $statuses): array
    {
        $rows = $this->db->table('orders')->select('order_number')->where('user_id', $userId)->whereIn('status', $statuses)->get()->getResultArray();

        return array_map(static fn (array $r): string => (string) $r['order_number'], $rows);
    }

    /** @param list<int> $orderIds @return list<string> relative file paths of payment proofs */
    public function proofFiles(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        $rows = $this->db->table('payment_proofs')->select('file_path')->whereIn('order_id', $orderIds)->get()->getResultArray();

        return array_values(array_filter(array_map(static fn (array $r): string => (string) $r['file_path'], $rows)));
    }

    /**
     * Deletes every personal-data row of the user (not the orders, not the users row).
     *
     * @param list<int> $orderIds
     * @return array<string,int> rows removed per table
     */
    public function deletePersonalRows(int $userId, ?string $email, array $orderIds): array
    {
        $n   = [];
        $del = function (string $label, \Closure $q) use (&$n): void {
            $q();
            $n[$label] = max(0, $this->db->affectedRows());
        };

        if ($orderIds !== []) {
            $del('payment_proofs', fn () => $this->db->table('payment_proofs')->whereIn('order_id', $orderIds)->delete());
            $del('coupon_redemptions_orders', fn () => $this->db->table('coupon_redemptions')->whereIn('order_id', $orderIds)->delete());
        }
        $del('coupon_redemptions', fn () => $this->db->table('coupon_redemptions')->where('user_id', $userId)->delete());

        $notif = $this->db->table('notifications')->select('id')->where('user_id', $userId)->get()->getResultArray();
        $subs  = $this->db->table('push_subscriptions')->select('id')->where('user_id', $userId)->get()->getResultArray();
        $nIds  = array_map(static fn (array $r): int => (int) $r['id'], $notif);
        $sIds  = array_map(static fn (array $r): int => (int) $r['id'], $subs);
        foreach (array_chunk($nIds, 200) as $chunk) {
            $this->db->table('push_outbox')->whereIn('notification_id', $chunk)->delete();
        }
        foreach (array_chunk($sIds, 200) as $chunk) {
            $this->db->table('push_outbox')->whereIn('subscription_id', $chunk)->delete();
        }

        foreach (['push_subscriptions', 'notifications', 'notification_preferences', 'wishlist_items', 'product_alerts', 'refresh_tokens'] as $t) {
            $del($t, fn () => $this->db->table($t)->where('user_id', $userId)->delete());
        }
        $del('email_outbox_user', fn () => $this->db->table('email_outbox')->where('user_id', $userId)->delete());

        if ($email !== null && $email !== '') {
            $e = strtolower($email);
            $del('otp_codes', fn () => $this->db->table('otp_codes')->whereIn('email', [$e, 'delete:' . $e])->delete());
            $del('email_outbox_email', fn () => $this->db->table('email_outbox')->where('to_email', $email)->delete());
        }

        return $n;
    }

    /** Strips personal data from the user's orders (keeps number, totals, status, dates and items). */
    public function anonymizeOrders(int $userId, string $nowUtc): int
    {
        $ids = $this->orderIds($userId);
        if ($ids === []) {
            return 0;
        }
        $this->db->table('orders')->where('user_id', $userId)->update([
            'delivery_address' => null,
            'delivery_phone'   => '',
            'customer_note'    => null,
            'courier_name'     => null,
            'courier_phone'    => null,
            'cancelled_reason' => null,
            'idempotency_key'  => null,
            'anonymized_at'    => $nowUtc,
        ]);
        foreach (array_chunk($ids, 200) as $chunk) {
            $this->db->table('order_events')->whereIn('order_id', $chunk)->update(['note' => null, 'meta' => null]);
        }
        $this->db->table('order_events')->where('actor_user_id', $userId)->update(['actor_user_id' => null]);

        return count($ids);
    }

    /** Removes the user as actor from the audit log and blanks entries that mention the user or the email. */
    public function scrubAudit(int $userId, ?string $email): void
    {
        $this->db->table('audit_logs')->where('user_id', $userId)->update(['user_id' => null, 'ip' => null, 'details' => '{"redacted":true}']);
        $this->db->table('audit_logs')->whereIn('entity', ['user', 'users'])->where('entity_id', $userId)->update(['details' => '{"redacted":true}']);
        if ($email !== null && $email !== '') {
            $this->db->table('audit_logs')->like('details', $email, 'both', null, true)->update(['details' => '{"redacted":true}']);
        }
    }

    /** Keeps a PII-free row (orders reference it) or removes the row when nothing references it. */
    public function finishUser(int $userId, string $nowUtc, bool $keepTombstone): void
    {
        if (!$keepTombstone) {
            $this->db->table('users')->where('id', $userId)->delete();

            return;
        }
        $this->db->table('users')->where('id', $userId)->update([
            'name'                  => 'حساب محذوف',
            'email'                 => "deleted+{$userId}" . self::ANON_EMAIL_DOMAIN,
            'phone'                 => null,
            'google_id'             => null,
            'avatar_url'            => null,
            'last_login_at'         => null,
            'is_active'             => 0,
            'deletion_requested_at' => null,
            'deletion_scheduled_at' => null,
            'deleted_at'            => $nowUtc,
            'updated_at'            => $nowUtc,
        ]);
    }

    /**
     * Retention step: orders anonymised long enough ago keep only their totals.
     *
     * @return int orders reduced
     */
    public function reduceOrders(string $createdBeforeUtc, string $nowUtc, int $limit): int
    {
        $rows = $this->db->table('orders')->select('id')
            ->where('anonymized_at IS NOT NULL')->where('totals_only_at IS NULL')
            ->whereIn('status', ['completed', 'cancelled', 'expired'])
            ->where('created_at <', $createdBeforeUtc)
            ->orderBy('id', 'ASC')->limit($limit)->get()->getResultArray();
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        if ($ids === []) {
            return 0;
        }
        $this->db->table('order_items')->whereIn('order_id', $ids)->delete();
        $this->db->table('order_events')->whereIn('order_id', $ids)->delete();
        $this->db->table('orders')->whereIn('id', $ids)->update(['totals_only_at' => $nowUtc]);

        return count($ids);
    }

    // ---- deletion request state -------------------------------------------------------------

    /** Sets the request only when none is pending (returns false if already pending). */
    public function markDeletionRequested(int $userId, string $requestedAt, string $scheduledAt): bool
    {
        $this->db->table('users')->where('id', $userId)->where('deletion_requested_at IS NULL')->where('purged_at IS NULL')
            ->update(['deletion_requested_at' => $requestedAt, 'deletion_scheduled_at' => $scheduledAt]);

        return $this->db->affectedRows() === 1;
    }

    /** Clears a pending request; true when there was one. */
    public function clearDeletionRequest(int $userId): bool
    {
        $this->db->table('users')->where('id', $userId)->where('deletion_requested_at IS NOT NULL')->where('purged_at IS NULL')
            ->update(['deletion_requested_at' => null, 'deletion_scheduled_at' => null]);

        return $this->db->affectedRows() === 1;
    }

    // ---- export -----------------------------------------------------------------------------

    /** @return array<string,mixed> */
    public function exportRows(int $userId): array
    {
        $user = $this->db->table('users')
            ->select('id, name, email, phone, role, avatar_url, email_verified_at, email_notifications, last_login_at, created_at, deletion_requested_at, deletion_scheduled_at')
            ->select('(google_id IS NOT NULL) AS google_linked', false)
            ->where('id', $userId)->get()->getRowArray();

        $orders = $this->db->table('orders')
            ->select('id, order_number, status, delivery_type, delivery_address, delivery_phone, customer_note, subtotal_sdg, discount_sdg, delivery_fee_sdg, coupon_code, coupon_discount_sdg, total_sdg, created_at')
            ->where('user_id', $userId)->orderBy('id', 'DESC')->limit(500)->get()->getResultArray();
        $counts = [];
        if ($orders !== []) {
            $rows = $this->db->table('order_items')->select('order_id, SUM(quantity) AS n', false)
                ->whereIn('order_id', array_column($orders, 'id'))->groupBy('order_id')->get()->getResultArray();
            foreach ($rows as $r) {
                $counts[(int) $r['order_id']] = (int) $r['n'];
            }
        }
        foreach ($orders as &$o) {
            $o['items_count'] = $counts[(int) $o['id']] ?? 0;
        }
        unset($o);

        $wishlist = $this->db->table('wishlist_items w')->select('w.product_id, p.name, p.slug, w.created_at')
            ->join('products p', 'p.id = w.product_id', 'left')->where('w.user_id', $userId)->orderBy('w.id', 'DESC')->get()->getResultArray();
        $alerts = $this->db->table('product_alerts a')->select('a.product_id, p.name, a.type, a.target_price, a.created_at, a.notified_at')
            ->join('products p', 'p.id = a.product_id', 'left')->where('a.user_id', $userId)->orderBy('a.id', 'DESC')->get()->getResultArray();
        $prefs = $this->db->table('notification_preferences')
            ->select('order_updates, payment_updates, price_alerts, announcements, price_lock')
            ->where('user_id', $userId)->get()->getRowArray();

        return ['user' => $user, 'orders' => $orders, 'wishlist' => $wishlist, 'alerts' => $alerts, 'prefs' => $prefs];
    }
}
