<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Libraries\SpecEngineSeeding;
use CodeIgniter\Database\Migration;

/**
 * Round C.7: adds seed options an existing spec-engine field lacks (Windows 11/10 Home and Pro under "os").
 * Additive and idempotent: never updates or deletes rows, does nothing while the engine tables are empty or missing
 * (the legacy schema already carries the same list). Runs from `POST /api/v1/internal/upgrade` (no shell needed).
 * The inserted ids are written to writable/spec-options-topup-*.json so they can be removed by hand if ever needed.
 */
class SpecOptionsTopUp extends Migration
{
    public function up()
    {
        $ids = SpecEngineSeeding::topUpOptions($this->db);
        if ($ids !== []) {
            @file_put_contents(WRITEPATH . 'spec-options-topup-' . gmdate('Ymd-His') . '.json', json_encode(['options' => $ids]));
            \App\Services\SpecSchemaService::flush();
        }
        log_message('notice', 'SpecOptionsTopUp: inserted ' . count($ids) . ' option(s).');
    }

    public function down()
    {
        // Additive data migration: rows are kept (they may already be used by products).
    }
}
