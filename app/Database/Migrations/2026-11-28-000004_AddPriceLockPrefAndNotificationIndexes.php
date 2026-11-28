<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Additive + idempotent: a `price_lock` preference column and read-path indexes for the notification center.
 *
 * Rollback (manual): ALTER TABLE notification_preferences DROP COLUMN price_lock;
 *   DROP INDEX idx_notifications_user_read_created ON notifications;
 */
class AddPriceLockPrefAndNotificationIndexes extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('notification_preferences') && !$this->db->fieldExists('price_lock', 'notification_preferences')) {
            $this->forge->addColumn('notification_preferences', [
                'price_lock' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            ]);
        }
        if ($this->db->tableExists('notifications')) {
            try {
                $this->db->query('CREATE INDEX idx_notifications_user_read_created ON notifications (user_id, read_at, created_at)');
            } catch (\Throwable $e) {
                // Already exists (re-run) — fine.
            }
        }
    }

    public function down()
    {
        // Non-destructive by design; see the rollback SQL above.
    }
}
