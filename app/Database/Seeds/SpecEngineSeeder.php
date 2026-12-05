<?php

declare(strict_types=1);

namespace App\Database\Seeds;

use App\Libraries\SpecEngineSeeding;
use App\Services\SpecSchemaService;
use CodeIgniter\Database\Seeder;

/**
 * Imports the legacy SpecSchema definitions (as a superset, see SpecSeedData) into
 * product_types / spec_fields / spec_options. Idempotent, additive and transactional: see SpecEngineSeeding.
 * Rows that already exist (matched by category + type + key) are never modified, and options are only seeded for
 * fields created by this run, so admin edits survive a re-run. Operators use `php spark specs:seed` (dry run first).
 */
class SpecEngineSeeder extends Seeder
{
    public function run()
    {
        $plan = SpecEngineSeeding::plan($this->db);
        if (!$plan['tables_ok']) {
            return;
        }
        SpecEngineSeeding::apply($this->db, $plan);
        SpecSchemaService::flush();
    }
}
