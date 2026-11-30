<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\PriceRecomputeService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * php spark prices:recompute [--all] [--chunk=200] [--seconds=20]
 * Recomputes the stored final prices (products.final_price_sdg) with PriceService::finalSdg. Without --all only
 * stale (NULL) rows are filled; --all marks every row stale first. Chunked and time-boxed: when the time box ends it
 * reports "more" and the next run (or cron tick) continues. Idempotent.
 */
class PricesRecompute extends BaseCommand
{
    protected $group       = 'Wex';
    protected $name        = 'prices:recompute';
    protected $description = 'Recompute stored final prices (rounded SDG) in chunks within a time box.';
    protected $usage       = 'prices:recompute [--all] [--chunk=200] [--seconds=20]';

    public function run(array $params)
    {
        $lock = fopen(WRITEPATH . 'cache/prices-recompute.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            CLI::write('another run is in progress, skipping');

            return;
        }
        $seconds = max(1, min(120, (int) (CLI::getOption('seconds') ?? 20)));
        $chunk   = (int) (CLI::getOption('chunk') ?? 200);
        $all     = CLI::getOption('all') !== null;
        $svc     = new PriceRecomputeService();
        if ($all) {
            $svc->markStale();
        }
        $r = $svc->recompute($chunk, microtime(true) + $seconds);
        CLI::write('products recomputed: ' . $r['updated'] . ($r['more'] ? ' (more left, run again)' : ' (done)'));
    }
}
