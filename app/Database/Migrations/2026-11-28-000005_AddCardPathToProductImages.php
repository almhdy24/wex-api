<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Additive + idempotent: product_images.card_path (640x480 4:3 cover crop used by product cards).
 * Old rows stay NULL and clients fall back to the original; `php spark images:cards` backfills.
 *
 * Rollback (manual): ALTER TABLE product_images DROP COLUMN card_path;
 */
class AddCardPathToProductImages extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('product_images') && !$this->db->fieldExists('card_path', 'product_images')) {
            $this->forge->addColumn('product_images', [
                'card_path' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            ]);
        }
    }

    public function down()
    {
        // Non-destructive by design; see the rollback SQL above.
    }
}
