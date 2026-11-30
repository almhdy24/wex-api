<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Additive: spec_index(product_id, field_key, value, num) powering catalog filters and facets.
 * Derived data only (rebuilt from products.spec_data); nothing existing is touched.
 * The next migration backfills it. down() drops only this table.
 */
class CreateSpecIndexTable extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('spec_index')) {
            return; // idempotent re-run
        }
        $this->forge->addField([
            'id'         => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'product_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'field_key'  => ['type' => 'VARCHAR', 'constraint' => 40],
            'value'      => ['type' => 'VARCHAR', 'constraint' => 120],
            'num'        => ['type' => 'DOUBLE', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['product_id', 'field_key', 'value']);
        $this->forge->addKey(['field_key', 'value', 'product_id']);
        $this->forge->addKey(['field_key', 'num']);
        $this->forge->createTable('spec_index');
    }

    public function down()
    {
        $this->forge->dropTable('spec_index', true);
    }
}
