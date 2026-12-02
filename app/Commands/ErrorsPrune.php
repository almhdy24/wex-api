<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\ErrorEventService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/** Deletes error_events rows older than 30 days (chunks of 500, bounded by a time budget). Also run daily by cron:run. */
class ErrorsPrune extends BaseCommand
{
    protected $group       = 'Wex';
    protected $name        = 'errors:prune';
    protected $description = 'Deletes error reference rows (error_events) older than 30 days in chunks of 500.';

    public function run(array $params)
    {
        $n = (new ErrorEventService())->prune(ErrorEventService::PRUNE_CHUNK, microtime(true) + 20.0);
        CLI::write('error_events pruned: ' . $n);
    }
}
