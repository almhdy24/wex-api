<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Additive: product_alerts. target_price is whole SDG (customers only see SDG). baseline_price_aed is an
 * internal snapshot used to detect "any price drop" and is never returned by the API.
 */
class CreateProductAlerts extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('product_alerts')) {
            return;
        }
        $this->forge->addField([
            'id'                 => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'user_id'            => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'product_id'         => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'type'               => ['type' => 'VARCHAR', 'constraint' => 20],
            'target_price'       => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'baseline_price_aed' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'created_at'         => ['type' => 'DATETIME', 'null' => true],
            'notified_at'        => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['user_id', 'product_id', 'type'], 'product_alerts_user_product_type_unique');
        $this->forge->addKey(['product_id', 'notified_at'], false, false, 'product_alerts_product_pending');
        $this->forge->createTable('product_alerts', true);
    }

    public function down()
    {
        $this->forge->dropTable('product_alerts', true);
    }
}
