<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Additive, idempotent common product fields. Reused, NOT duplicated: stock_quantity,
 * warranty_text, is_draft/is_active (product status is derived from them, see ProductStatus),
 * product_images.sort_order (gallery order).
 * down() drops only the columns added here.
 */
class AddProductCommonFields extends Migration
{
    private const COLUMNS = [
        'condition_grade' => ['type' => 'VARCHAR', 'constraint' => 5, 'null' => true],   // new|A|B|C
        'warranty_days'   => ['type' => 'INT', 'constraint' => 11, 'null' => true],
        'included_items'  => ['type' => 'TEXT', 'null' => true],                        // JSON array of values
        'private_notes'   => ['type' => 'TEXT', 'null' => true],                        // admin only
        'serial_number'   => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true], // admin only (serial / IMEI)
        'sku'             => ['type' => 'VARCHAR', 'constraint' => 60, 'null' => true],
    ];

    public function up()
    {
        if (!$this->db->tableExists('products')) {
            return;
        }
        $add = [];
        foreach (self::COLUMNS as $name => $def) {
            if (!$this->db->fieldExists($name, 'products')) {
                $add[$name] = $def;
            }
        }
        if ($add !== []) {
            $this->forge->addColumn('products', $add);
        }
        $idx = $this->db->getIndexData('products');
        if (!array_key_exists('products_sku_index', $idx)) {
            $this->db->query('CREATE INDEX products_sku_index ON ' . $this->db->prefixTable('products') . ' (sku)');
        }
    }

    public function down()
    {
        if (!$this->db->tableExists('products')) {
            return;
        }
        if ($this->db->DBDriver === 'SQLite3') {
            $this->db->query('DROP INDEX IF EXISTS products_sku_index');
        } elseif (array_key_exists('products_sku_index', $this->db->getIndexData('products'))) {
            $this->db->query('DROP INDEX products_sku_index ON ' . $this->db->prefixTable('products'));
        }
        foreach (array_keys(self::COLUMNS) as $name) {
            if ($this->db->fieldExists($name, 'products')) {
                $this->forge->dropColumn('products', $name);
            }
        }
    }
}
