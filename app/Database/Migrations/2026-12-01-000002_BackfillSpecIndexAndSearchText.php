<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Services\CatalogIndexService;
use App\Services\SpecSchemaService;
use CodeIgniter\Database\Migration;

/**
 * Data backfill: fills spec_index and rebuilds products.search_text (new Arabic normalisation and
 * "title, brand, model, searchable specs" scope) in chunks. Idempotent and re-runnable
 * (`php spark catalog:reindex` does the same on demand). Pre-checks: both tables must exist; a failing
 * chunk rolls back alone and the migration aborts with the offending id range.
 * down(): the derived rows are intentionally kept (they are rebuilt data, not user data).
 */
class BackfillSpecIndexAndSearchText extends Migration
{
    public function up()
    {
        if (!$this->db->tableExists('products') || !$this->db->tableExists('spec_index') || !$this->db->fieldExists('search_text', 'products')) {
            return;
        }
        SpecSchemaService::flush();
        (new CatalogIndexService())->rebuildAll(200);
    }

    public function down()
    {
    }
}
