<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\RetentionService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class RetentionSweep extends BaseCommand
{
    protected $group       = 'WEX';
    protected $name        = 'retention:sweep';
    protected $description = 'Deletes expired tokens/OTPs/outbox rows/old notifications, drops old audit IPs and stale mail log files.';

    public function run(array $params)
    {
        foreach ((new RetentionService())->sweep() as $k => $n) {
            CLI::write(str_pad($k, 20) . $n);
        }
    }
}
