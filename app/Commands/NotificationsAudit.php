<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\NotificationAuditService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * notifications:audit (read-only). Lists admin-only notifications and device bindings that reached a user who is not
 * admin/staff. Prints counts and ids only; deleting or fixing anything is a separate, deliberate step.
 * Exit code 0 = clean, 1 = leaks found.
 */
class NotificationsAudit extends BaseCommand
{
    protected $group       = 'Push';
    protected $name        = 'notifications:audit';
    protected $description = 'Read-only: finds admin-only notifications/devices owned by non-admin users (counts and ids only).';
    protected $usage       = 'notifications:audit';

    public function run(array $params)
    {
        $r = (new NotificationAuditService())->run();

        CLI::write('notifications:audit (read-only, counts and ids only)');
        CLI::write('admin-only types seen: ' . ($r['admin_types'] === [] ? '-' : implode(',', $r['admin_types'])));
        CLI::write('admin-only notifications owned by non-staff users: ' . $r['notifications']['count']);
        CLI::write('  notification ids: ' . $this->ids($r['notifications']['ids']));
        CLI::write('admin-only pushes sent to devices of non-staff users or guests: ' . $r['deliveries']['count']);
        CLI::write('  outbox ids: ' . $this->ids($r['deliveries']['outbox_ids']));
        CLI::write('  subscription (device) ids: ' . $this->ids($r['deliveries']['subscription_ids']));
        CLI::write('  device owner user ids: ' . $this->ids($r['deliveries']['user_ids']));
        CLI::write('devices bound to a user but to no login session (cannot be verified): ' . $r['unbound_session_devices']);
        CLI::write($r['leaks'] === 0 ? 'RESULT: clean' : 'RESULT: LEAKS FOUND (' . $r['leaks'] . ')');

        return $r['leaks'] === 0 ? EXIT_SUCCESS : EXIT_ERROR;
    }

    /** @param list<int> $ids */
    private function ids(array $ids): string
    {
        return $ids === [] ? '-' : implode(',', $ids);
    }
}
