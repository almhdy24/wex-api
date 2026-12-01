<?php

declare(strict_types=1);

namespace App\Services;

use Config\PushTemplates;
use Config\Wex;

/**
 * Read-only audit behind `php spark notifications:audit` (Round C.1 A1).
 * Finds admin-only notifications (type admin_*) that belong to, or were pushed to a device bound to, a user who is not
 * admin/staff (or to a device bound to nobody). It reports counts and ids only: no titles, bodies, emails or tokens,
 * and it never writes or deletes anything.
 */
final class NotificationAuditService
{
    public const MAX_IDS = 500;

    /**
     * @return array{
     *   admin_types: list<string>,
     *   notifications: array{count:int, ids:list<int>},
     *   deliveries: array{count:int, outbox_ids:list<int>, subscription_ids:list<int>, user_ids:list<int>},
     *   unbound_session_devices: int,
     *   leaks: int
     * }
     */
    public function run(): array
    {
        $db = \Config\Database::connect();

        $adminTypes = [];
        foreach ($db->table('notifications')->select('type')->distinct()->get()->getResultArray() as $r) {
            if (PushTemplates::isAdminOnly((string) $r['type'])) {
                $adminTypes[] = (string) $r['type'];
            }
        }
        sort($adminTypes);

        $staff = [Wex::ROLE_ADMIN, Wex::ROLE_STAFF];

        $notifIds = [];
        $delivery = ['outbox' => [], 'subs' => [], 'users' => []];

        if ($adminTypes !== []) {
            $rows = $db->table('notifications n')
                ->select('n.id')
                ->join('users u', 'u.id = n.user_id', 'left')
                ->whereIn('n.type', $adminTypes)
                ->groupStart()->where('u.id IS NULL', null, false)->orWhereNotIn('u.role', $staff)->groupEnd()
                ->orderBy('n.id', 'ASC')
                ->get()->getResultArray();
            $notifIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);

            $rows = $db->table('push_outbox o')
                ->select('o.id AS outbox_id, o.subscription_id, s.user_id')
                ->join('notifications n', 'n.id = o.notification_id')
                ->join('push_subscriptions s', 's.id = o.subscription_id')
                ->join('users u', 'u.id = s.user_id', 'left')
                ->whereIn('n.type', $adminTypes)
                ->groupStart()->where('u.id IS NULL', null, false)->orWhereNotIn('u.role', $staff)->groupEnd()
                ->orderBy('o.id', 'ASC')
                ->get()->getResultArray();
            foreach ($rows as $r) {
                $delivery['outbox'][] = (int) $r['outbox_id'];
                $delivery['subs'][]   = (int) $r['subscription_id'];
                if ($r['user_id'] !== null) {
                    $delivery['users'][] = (int) $r['user_id'];
                }
            }
        }

        $unbound = $db->table('push_subscriptions')->where('user_id IS NOT NULL', null, false)->where('session_family IS NULL', null, false)->countAllResults();

        return [
            'admin_types'   => $adminTypes,
            'notifications' => ['count' => count($notifIds), 'ids' => array_slice($notifIds, 0, self::MAX_IDS)],
            'deliveries'    => [
                'count'            => count($delivery['outbox']),
                'outbox_ids'       => array_slice($delivery['outbox'], 0, self::MAX_IDS),
                'subscription_ids' => array_slice(array_values(array_unique($delivery['subs'])), 0, self::MAX_IDS),
                'user_ids'         => array_slice(array_values(array_unique($delivery['users'])), 0, self::MAX_IDS),
            ],
            'unbound_session_devices' => $unbound,
            'leaks'                   => count($notifIds) + count($delivery['outbox']),
        ];
    }
}
