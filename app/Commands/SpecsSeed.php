<?php

namespace App\Commands;

use App\Libraries\SpecEngineSeeding;
use App\Services\SpecSchemaService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * php spark specs:seed [--dry-run] [--apply] [--map laptops=slug,...]
 * Without --apply nothing is written: the command prints exactly what --apply would insert.
 */
class SpecsSeed extends BaseCommand
{
    protected $group       = 'Wex';
    protected $name        = 'specs:seed';
    protected $description = 'Additive, idempotent import of the spec definitions into the engine tables (dry run unless --apply).';
    protected $usage       = 'specs:seed [--dry-run] [--apply] [--map laptops=laptop-pcs,phones=mobiles]';

    public function run(array $params)
    {
        $apply = SpecEngineSeeding::cliOption('apply') !== null && SpecEngineSeeding::cliOption('dry-run') === null;
        $map = [];
        foreach (array_filter(explode(',', (string) SpecEngineSeeding::cliOption('map'))) as $pair) {
            [$a, $b] = array_pad(explode('=', $pair, 2), 2, '');
            if ($a !== '' && $b !== '') {
                $map[trim($a)] = trim($b);
            }
        }
        $db = \Config\Database::connect();
        $plan = SpecEngineSeeding::plan($db, $map);
        foreach (self::describe($plan) as $line) {
            CLI::write($line);
        }
        if (!$plan['tables_ok']) {
            CLI::error('Engine tables are missing: run php spark migrate first. Nothing written.');
            return EXIT_ERROR;
        }
        if (!$apply) {
            CLI::write('DRY RUN: nothing was written. Re-run with --apply to insert the rows above.', 'yellow');
            return EXIT_SUCCESS;
        }
        try {
            $manifest = SpecEngineSeeding::apply($db, $plan);
        } catch (\Throwable $e) {
            CLI::error('Seed failed and was rolled back: ' . $e->getMessage());
            return EXIT_ERROR;
        }
        SpecSchemaService::flush();
        $file = WRITEPATH . 'spec-seed-' . gmdate('Ymd-His') . '.json';
        if ($manifest['fields'] || $manifest['types']) {
            file_put_contents($file, json_encode($manifest));
            CLI::write("Inserted {$this->n($manifest['types'])} types, {$this->n($manifest['fields'])} fields, {$this->n($manifest['options'])} options.", 'green');
            CLI::write("Rollback manifest: {$file}");
            CLI::write('Next: php spark catalog:reindex, then php spark specs:audit', 'yellow');
        } else {
            CLI::write('Nothing to insert: the engine already has every definition (no-op).', 'green');
        }
        return EXIT_SUCCESS;
    }

    private function n(array $a): int
    {
        return count($a);
    }

    /** @return list<string> */
    public static function describe(array $plan): array
    {
        $L = [];
        if (!$plan['tables_ok']) {
            return ['engine tables missing'];
        }
        foreach ($plan['categories'] as $slug => $c) {
            $L[] = sprintf('category %s (db slug "%s", id %d)', $slug, $c['db_slug'], $c['category_id']);
            foreach ($c['types'] as $t) {
                if (!$t['exists']) {
                    $L[] = sprintf('  + type  %s "%s"', $t['key'], $t['label']);
                }
            }
            foreach ($c['fields'] as $f) {
                if (!$f['exists']) {
                    $L[] = sprintf('  + field %s%s [%s] options=%d "%s"', $f['type_key'] ? $f['type_key'] . '.' : '', $f['key'], $f['type'], $f['options'], $f['label']);
                }
            }
        }
        foreach ($plan['skipped'] as $s) {
            $L[] = sprintf('SKIPPED: no category with slug "%s" (use --map <definition>=<slug>)', $s);
        }
        $t = $plan['totals'];
        $L[] = sprintf('TOTAL to insert: %d types, %d fields, %d options (existing rows are never touched)', $t['types'], $t['fields'], $t['options']);
        return $L;
    }
}
