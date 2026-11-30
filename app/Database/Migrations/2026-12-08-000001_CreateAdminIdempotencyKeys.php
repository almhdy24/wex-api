<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Additive: Idempotency-Key store for admin actions that must not run twice (push broadcast).
 * One row per (user, scope, key); stores the request hash and, once finished, the response to replay.
 * Rows expire after 24 h (purged lazily and by retention:sweep). Rollback: down() drops the table.
 */
class CreateAdminIdempotencyKeys extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('admin_idempotency_keys')) {
            return;
        }
        $this->forge->addField([
            'id'            => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'user_id'       => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'scope'         => ['type' => 'VARCHAR', 'constraint' => 40],
            'key_value'     => ['type' => 'VARCHAR', 'constraint' => 64],
            'request_hash'  => ['type' => 'CHAR', 'constraint' => 64],
            'status'        => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'pending'], // pending | done
            'response_json' => ['type' => 'TEXT', 'null' => true],
            'created_at'    => ['type' => 'DATETIME'],
            'expires_at'    => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['user_id', 'scope', 'key_value']);
        $this->forge->addKey('expires_at');
        $this->forge->createTable('admin_idempotency_keys', true);
    }

    public function down()
    {
        $this->forge->dropTable('admin_idempotency_keys', true);
    }
}
