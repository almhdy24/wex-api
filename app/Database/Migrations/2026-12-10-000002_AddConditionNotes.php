<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Round C 5.3: products.condition_notes (nullable, public): the seller's plain description of visible wear,
 * required reading for grade C ("details in the condition notes"). Additive, idempotent; down() drops it.
 */
class AddConditionNotes extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('products') && !$this->db->fieldExists('condition_notes', 'products')) {
            $this->forge->addColumn('products', [
                'condition_notes' => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            ]);
        }
    }

    public function down()
    {
        if ($this->db->tableExists('products') && $this->db->fieldExists('condition_notes', 'products')) {
            $this->forge->dropColumn('products', 'condition_notes');
        }
    }
}
