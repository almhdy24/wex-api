<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Phase 1.6 (additive, no data change). Audit found these already present and therefore NOT repeated:
 * orders.order_number unique, orders (user_id,status,created_at), products (category_id,is_active),
 * products.slug unique, spec_index lookups, notifications (user_id,read_at,created_at),
 * product_alerts and wishlist_items unique pairs.
 * Added here: admin order list filter by status, gallery ordering, order timeline.
 * Rollback: down() drops only the indexes created here.
 */
class AddPerfIndexesPhase16 extends Migration
{
    private const INDEXES = [
        'orders'        => ['orders_status_created_index', 'status, created_at'],
        'product_images' => ['product_images_product_sort_index', 'product_id, sort_order'],
        'order_events'  => ['order_events_order_created_index', 'order_id, created_at'],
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
