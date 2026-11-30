<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Sent-mail counters per UTC day and hour (docs/HOSTING-LIMITS.md email caps). Additive. */
class CreateEmailUsage extends Migration
{
    public function up()
    {
        $db = \Config\Database::connect();
        if ($db->tableExists('email_usage')) {
            return;
        }
        $this->forge->addField([
            'id'          => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'period_type' => ['type' => 'VARCHAR', 'constraint' => 4],   // day | hour
            'period'      => ['type' => 'VARCHAR', 'constraint' => 13],  // 2026-11-30 | 2026-11-30 14 (UTC)
            'class'       => ['type' => 'VARCHAR', 'constraint' => 8],   // otp | other | test
            'sent'        => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'default' => 0],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['period_type', 'period', 'class']);
        $this->forge->createTable('email_usage', true);
    }

    public function down()
    {
        $this->forge->dropTable('email_usage', true);
    }
}
