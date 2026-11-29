<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Phase 7 (additive). Composite indexes for the two hottest list queries:
 *  - customer orders list: WHERE user_id = ? [AND status = ?] ORDER BY created_at DESC
 *  - catalog by category:  WHERE category_id = ? AND is_active = 1
 * Already present and therefore not repeated: orders.order_number (unique), notifications
 * (user_id, read_at, created_at) and promotions (placement, is_active).
 * Rollback: down() drops both indexes (no data change).
 */
class AddCompositeListIndexes extends Migration
{
    private const INDEXES = [
        'orders'   => ['orders_user_status_created_index', 'user_id, status, created_at'],
        'products' => ['products_category_active_index', 'category_id, is_active'],
    ];

    public function up()
    {
        foreach (self::INDEXES as $table => [$name, $cols]) {
            if ($this->db->tableExists($table) && !array_key_exists($name, $this->db->getIndexData($table))) {
                $this->db->query('CREATE INDEX ' . $name . ' ON ' . $this->db->prefixTable($table) . ' (' . $cols . ')');
            }
        }
    }

    public function down()
    {
        foreach (self::INDEXES as $table => [$name]) {
            if (!$this->db->tableExists($table) || !array_key_exists($name, $this->db->getIndexData($table))) {
                continue;
            }
            if ($this->db->DBDriver === 'SQLite3') {
                $this->db->query('DROP INDEX IF EXISTS ' . $name);
            } else {
                $this->db->query('DROP INDEX ' . $name . ' ON ' . $this->db->prefixTable($table));
            }
        }
    }
}
