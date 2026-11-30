<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * R-06 (additive): orders.idempotency_hash = sha256 of the canonical checkout request, so an
 * Idempotency-Key reused with a different body is rejected instead of returning an unrelated order.
 * Existing rows keep NULL (their replays are still accepted).
 * Rollback: down() drops the column.
 */
class AddOrderIdempotencyHash extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('orders') && !$this->db->fieldExists('idempotency_hash', 'orders')) {
            $this->forge->addColumn('orders', [
                'idempotency_hash' => ['type' => 'CHAR', 'constraint' => 64, 'null' => true],
            ]);
        }
    }

    public function down()
    {
        if ($this->db->tableExists('orders') && $this->db->fieldExists('idempotency_hash', 'orders')) {
            $this->forge->dropColumn('orders', 'idempotency_hash');
        }
    }
}
