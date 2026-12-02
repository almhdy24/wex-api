<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Widens admin_idempotency_keys.key_value from 64 to 120 chars (receipt-upload keys may be longer).
 * Widening is non-destructive. down() deletes keys longer than 64 (24 h lifetime, safe) and narrows back.
 */
class WidenAdminIdempotencyKeyValue extends Migration
{
    public function up()
    {
        if (!$this->db->tableExists('admin_idempotency_keys')) {
            return;
        }
        $this->forge->modifyColumn('admin_idempotency_keys', [
            'key_value' => ['name' => 'key_value', 'type' => 'VARCHAR', 'constraint' => 120],
        ]);
    }

    public function down()
    {
        if (!$this->db->tableExists('admin_idempotency_keys')) {
            return;
        }
        $this->db->table('admin_idempotency_keys')->where('CHAR_LENGTH(key_value) >', 64, false)->delete();
        $this->forge->modifyColumn('admin_idempotency_keys', [
            'key_value' => ['name' => 'key_value', 'type' => 'VARCHAR', 'constraint' => 64],
        ]);
    }
}
