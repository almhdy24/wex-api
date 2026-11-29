<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;

/**
 * Alias of `push:reminders` under the notification-center naming.
 * Sends the 60-minute and 15-minute price-lock reminders (once per window per order, tag-deduplicated).
 *
 *   * * * * * cd /path/to/wex-api && php spark notifications:price-lock-reminders >> /dev/null 2>&1
 * `php spark cron:run` already runs it, so a single cron entry is enough.
 */
class NotificationsPriceLockReminders extends BaseCommand
{
    protected $group       = 'Notifications';
    protected $name        = 'notifications:price-lock-reminders';
    protected $description = 'Sends price-lock expiring reminders (alias of push:reminders).';
    protected $usage       = 'notifications:price-lock-reminders [review_minutes=30]';

    public function run(array $params)
    {
        command('push:reminders ' . implode(' ', array_map('intval', $params)));
    }
}
