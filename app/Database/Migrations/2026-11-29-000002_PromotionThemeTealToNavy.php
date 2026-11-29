<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Brand change: the promotion theme `teal` is now `navy`. Data-only, idempotent.
 * Rollback: down() is a no-op because converted rows cannot be told apart from new `navy` rows;
 * the API still accepts `teal` and serves it as `navy`, so nothing breaks either way.
 */
class PromotionThemeTealToNavy extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('promotions')) {
            $this->db->table('promotions')->where('theme', 'teal')->update(['theme' => 'navy']);
        }
    }

    public function down()
    {
        // no-op by design, see the class comment
    }
}
