<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Data-only, idempotent, deletes nothing. BACK UP THE PRODUCTION DATABASE BEFORE RUNNING (docs/PAGES-FORMAT.md).
 *  1. Old FAQ entries (faq_items stays until Round C.5) are appended to the seeded 'faq' page; an admin-edited page is left
 *     alone and the entries are listed in writable/pages-faq-migration.json (App\Services\FaqPageConverter).
 *  2. The legacy 'privacy-policy' row is deactivated once 'privacy' exists (App\Services\LegacyPagesDeactivator,
 *     report writable/pages-legacy-deactivated.json). Aborts loudly if two pages share a slug.
 * On a fresh upgrade the 8 pages are seeded AFTER the migrations, so POST /internal/upgrade runs both steps again after
 * seeding (same code, a no-op when done).
 * down(): nothing to undo structurally. A converted FAQ page is restorable from page_revisions (admin) and a deactivated
 * page can be re-activated from the admin; reverting automatically could overwrite later admin edits.
 */
class MigrateFaqAndDeactivateLegacyPages extends Migration
{
    public function up()
    {
        (new \App\Services\LegacyPagesDeactivator())->run();
        (new \App\Services\FaqPageConverter())->run();
    }

    public function down()
    {
        // intentionally empty (see class comment)
    }
}
