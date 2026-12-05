<?php

namespace App\Commands;

use App\Libraries\SpecEngineAudit;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/** php spark specs:audit — read-only report on the spec engine (tables, categories, shape, products). */
class SpecsAudit extends BaseCommand
{
    protected $group       = 'Wex';
    protected $name        = 'specs:audit';
    protected $description = 'Read-only: is the spec engine populated, which schema shape the admin gets, how products store specs.';

    public function run(array $params)
    {
        foreach (SpecEngineAudit::lines(SpecEngineAudit::report(\Config\Database::connect())) as $line) {
            CLI::write($line);
        }
    }
}
