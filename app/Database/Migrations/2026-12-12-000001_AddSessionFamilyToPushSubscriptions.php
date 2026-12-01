<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Round C.1 A1: a device token belongs to the login session that registered it.
 * push_subscriptions.session_family = refresh_tokens.family_id of that session (the access token's `sid` claim).
 * Logout deletes the rows of its session, and delivery skips a row whose session is no longer alive, so a
 * device that was handed to another person can never keep receiving the previous account's events.
 * Nullable: rows registered before this migration (or by a client without `sid`) stay NULL; they are
 * listed by `php spark notifications:audit`. Additive and idempotent; down() drops it.
 */
class AddSessionFamilyToPushSubscriptions extends Migration
{
    private const INDEX = 'push_subscriptions_session_family_index';

    public function up()
    {
        if ($this->db->tableExists('push_subscriptions') && !$this->db->fieldExists('session_family', 'push_subscriptions')) {
            $this->forge->addColumn('push_subscriptions', [
                'session_family' => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true],
            ]);
            $this->db->resetDataCache();
            $this->db->query('CREATE INDEX ' . self::INDEX . ' ON ' . $this->db->prefixTable('push_subscriptions') . ' (session_family)');
        }
    }

    public function down()
    {
        if ($this->db->tableExists('push_subscriptions') && $this->db->fieldExists('session_family', 'push_subscriptions')) {
            $this->dropIndex();
            $this->forge->dropColumn('push_subscriptions', 'session_family');
        }
    }

    private function dropIndex(): void
    {
        if (!array_key_exists(self::INDEX, $this->db->getIndexData('push_subscriptions'))) {
            return;
        }
        if ($this->db->DBDriver === 'SQLite3') {
            $this->db->query('DROP INDEX IF EXISTS ' . self::INDEX);
        } else {
            $this->db->query('DROP INDEX ' . self::INDEX . ' ON ' . $this->db->prefixTable('push_subscriptions'));
        }
    }
}
