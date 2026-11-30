<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\AuditRedactService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/** php spark audit:redact [--from-id=0] [--budget=15] : one-off scrub of secrets/bank numbers in old audit rows. */
class AuditRedact extends BaseCommand
{
    protected $group       = 'WEX';
    protected $name        = 'audit:redact';
    protected $description = 'Scrub secrets and raw bank numbers from existing audit_logs.details (chunked, time-boxed, resumable).';
    protected $usage       = 'audit:redact [--from-id=0] [--budget=15]';

    public function run(array $params)
    {
        $from   = max(0, (int) (CLI::getOption('from-id') ?? 0));
        $budget = (float) (CLI::getOption('budget') ?? 15);
        $r      = (new AuditRedactService())->run($from, max(1.0, min(25.0, $budget)));
        CLI::write("scanned {$r['scanned']}, scrubbed {$r['scrubbed']}, last id {$r['last_id']}");
        CLI::write($r['done'] ? 'done' : "not finished: run again with --from-id={$r['last_id']}");
    }
}
