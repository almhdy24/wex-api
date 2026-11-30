<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\AccountPurgeService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/** php spark accounts:purge [--limit=25] — purges accounts past the deletion grace period (idempotent, chunked, locked). */
class AccountsPurge extends BaseCommand
{
    protected $group       = 'Wex';
    protected $name        = 'accounts:purge';
    protected $description = 'Delete personal data of accounts whose deletion grace period is over; reduce old anonymised orders.';
    protected $usage       = 'accounts:purge [--limit=25]';

    public function run(array $params)
    {
        $limit = (int) (CLI::getOption('limit') ?? 25);
        $r     = (new AccountPurgeService())->purgeDue(max(1, min(200, $limit)));
        if ($r['busy']) {
            CLI::write('another run is in progress, skipping');

            return;
        }
        CLI::write("accounts purged: {$r['purged']}, orders reduced to totals: {$r['orders_reduced']}");
    }
}
