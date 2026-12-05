<?php

namespace App\Commands;

use App\Libraries\SpecEngineSeeding;
use App\Services\SpecSchemaService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/** php spark specs:rollback --manifest <writable/spec-seed-time.json> [--apply] — removes exactly the rows a seed inserted. */
class SpecsSeedRollback extends BaseCommand
{
    protected $group       = 'Wex';
    protected $name        = 'specs:rollback';
    protected $description = 'Undo one specs:seed run from its manifest (dry run unless --apply). Products are never touched.';
    protected $usage       = 'specs:rollback --manifest <file> [--apply]';

    public function run(array $params)
    {
        $file = (string) SpecEngineSeeding::cliOption('manifest');
        $m = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($m)) {
            CLI::error('Give --manifest <file written by specs:seed> (see writable/spec-seed-*.json).');
            return EXIT_ERROR;
        }
        $apply = SpecEngineSeeding::cliOption('apply') !== null;
        $res = SpecEngineSeeding::rollback(\Config\Database::connect(), $m, $apply);
        CLI::write(sprintf('%s %d options, %d fields, %d types', $apply ? 'Removed' : 'Would remove', $res['options'], $res['fields'], $res['types']));
        foreach ($res['kept'] as $k) {
            CLI::write('kept: ' . $k, 'yellow');
        }
        if ($apply) {
            SpecSchemaService::flush();
            CLI::write('Done. The admin falls back to the legacy shape for categories left without fields. Run php spark catalog:reindex.', 'green');
        } else {
            CLI::write('DRY RUN: nothing was removed. Add --apply to remove.', 'yellow');
        }
        return EXIT_SUCCESS;
    }
}
