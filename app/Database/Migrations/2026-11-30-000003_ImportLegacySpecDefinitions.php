<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Imports the legacy code-defined spec schema (and the new Laptops/Phones/Accessories definitions)
 * into the engine tables so nothing is lost. Idempotent (see SpecEngineSeeder).
 * down(): no-op; dropping the tables is CreateSpecEngineTables::down(), and the API falls back
 * to the legacy SpecSchema whenever the tables are empty or missing.
 */
class ImportLegacySpecDefinitions extends Migration
{
    public function up()
    {
        (new \App\Database\Seeds\SpecEngineSeeder(config('Database')))->run();
    }

    public function down()
    {
        // Intentionally empty: imported rows are removed with their tables.
    }
}
