<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Additive: wishlist_items (one row per user+product). Existing tables untouched. */
class CreateWishlistItems extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('wishlist_items')) {
            return;
        }
        $this->forge->addField([
            'id'         => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'user_id'    => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'product_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['user_id', 'product_id'], 'wishlist_user_product_unique');
        $this->forge->addKey('product_id');
        $this->forge->createTable('wishlist_items', true);
    }

    public function down()
    {
        $this->forge->dropTable('wishlist_items', true);
    }
}
