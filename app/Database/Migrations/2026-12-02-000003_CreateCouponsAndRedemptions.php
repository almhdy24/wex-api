<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Additive: coupons, coupon_redemptions, and three nullable/defaulted columns on orders
 * (coupon_id, coupon_code, coupon_discount_sdg). Existing rows keep NULL/0 = "no coupon".
 * Every step checks existence first, so a partial earlier run can be re-run safely.
 */
class CreateCouponsAndRedemptions extends Migration
{
    public function up()
    {
        if (!$this->db->tableExists('coupons')) {
            $this->forge->addField([
                'id'             => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'code'           => ['type' => 'VARCHAR', 'constraint' => 32],
                'type'           => ['type' => 'VARCHAR', 'constraint' => 10],
                'value'          => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'min_total'      => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'default' => 0],
                'max_uses'       => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'used_count'     => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'default' => 0],
                'per_user_limit' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'starts_at'      => ['type' => 'DATETIME', 'null' => true],
                'ends_at'        => ['type' => 'DATETIME', 'null' => true],
                'active'         => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
                'created_at'     => ['type' => 'DATETIME', 'null' => true],
                'updated_at'     => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addUniqueKey('code', 'coupons_code_unique');
            $this->forge->createTable('coupons', true);
        }

        if (!$this->db->tableExists('coupon_redemptions')) {
            $this->forge->addField([
                'id'          => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'coupon_id'   => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'user_id'     => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'order_id'    => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'amount_sdg'  => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'default' => 0],
                'created_at'  => ['type' => 'DATETIME', 'null' => true],
                'released_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addUniqueKey('order_id', 'coupon_redemptions_order_unique');
            $this->forge->addKey(['coupon_id', 'user_id'], false, false, 'coupon_redemptions_coupon_user');
            $this->forge->createTable('coupon_redemptions', true);
        }

        if ($this->db->tableExists('orders')) {
            $add = [];
            if (!$this->db->fieldExists('coupon_id', 'orders')) {
                $add['coupon_id'] = ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true];
            }
            if (!$this->db->fieldExists('coupon_code', 'orders')) {
                $add['coupon_code'] = ['type' => 'VARCHAR', 'constraint' => 32, 'null' => true];
            }
            if (!$this->db->fieldExists('coupon_discount_sdg', 'orders')) {
                $add['coupon_discount_sdg'] = ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'default' => 0];
            }
            if ($add !== []) {
                $this->forge->addColumn('orders', $add);
            }
        }
    }

    public function down()
    {
        if ($this->db->tableExists('orders')) {
            foreach (['coupon_id', 'coupon_code', 'coupon_discount_sdg'] as $col) {
                if ($this->db->fieldExists($col, 'orders')) {
                    $this->forge->dropColumn('orders', $col);
                }
            }
        }
        $this->forge->dropTable('coupon_redemptions', true);
        $this->forge->dropTable('coupons', true);
    }
}
