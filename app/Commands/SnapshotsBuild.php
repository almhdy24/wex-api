<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\SnapshotService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Writes the public JSON snapshots (home, categories, brands, products-top, shop) under the web root snapshots/.
 * `snapshots:build` rebuilds only when due (older than 5 min or marked dirty); `--force` rebuilds now.
 * The cron runner calls the same service on every tick.
 */
class SnapshotsBuild extends BaseCommand
{
    protected $group       = 'Wex';
    protected $name        = 'snapshots:build';
    protected $description = 'Builds the static JSON snapshots served without PHP (app/web offline fallback).';
    protected $usage       = 'snapshots:build [--force]';

    public function run(array $params)
    {
        $svc    = new SnapshotService();
        $result = array_key_exists('force', $params) || CLI::getOption('force') !== null ? $svc->buildAll() : $svc->rebuildDue();
        CLI::write(json_encode(['dir' => $svc->dir(), 'written' => $result], JSON_UNESCAPED_UNICODE));

        return EXIT_SUCCESS;
    }
}
