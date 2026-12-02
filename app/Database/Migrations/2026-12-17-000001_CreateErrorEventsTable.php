<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * error_events: one row per failed request, keyed by the client-visible reference (X-Request-Id, 32 hex).
 * Additive (new table). No tokens, bodies, headers, emails, IPs or query strings by design: see
 * docs/ERROR-LOOKUP.md. 30-day retention via `php spark errors:prune`. down() drops the table.
 */
class CreateErrorEventsTable extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('error_events')) {
            return;
        }
        $this->forge->addField([
            'id'              => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'ref'             => ['type' => 'CHAR', 'constraint' => 32],
            'created_at'      => ['type' => 'DATETIME'],
            'method'          => ['type' => 'VARCHAR', 'constraint' => 8],
            'path'            => ['type' => 'VARCHAR', 'constraint' => 255],
            'status'          => ['type' => 'SMALLINT', 'constraint' => 5, 'unsigned' => true],
            'exception_class' => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true],
            'safe_message'    => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true],
            'user_id'         => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'app_version'     => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'platform'        => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'unknown'],
            'duration_ms'     => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'ip_hash'         => ['type' => 'CHAR', 'constraint' => 16, 'null' => true],
            'repeat_count'    => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'default' => 0],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('ref', 'uq_error_events_ref');
        $this->forge->addKey('created_at', false, false, 'idx_error_events_created');
        $this->forge->addKey(['status', 'id'], false, false, 'idx_error_events_status');
        $this->forge->createTable('error_events', true);
    }

    public function down()
    {
        $this->forge->dropTable('error_events', true);
    }
}
