<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * R-19 (additive, indexes only): lookups used by account purge and retention.
 * Already present and not repeated: order_events(actor_user_id), audit_logs(user_id) and (entity,entity_id),
 * otp_codes(email), users(deletion_scheduled_at), coupon_redemptions(order_id).
 * Rollback: down() drops only the indexes created here.
 */
class AddPurgePathIndexes extends Migration
{
    private const INDEXES = [
        'email_outbox'       => [['email_outbox_user_index', 'user_id'], ['email_outbox_to_email_index', 'to_email']],
        'orders'             => [['orders_anonymized_totals_index', 'anonymized_at, totals_only_at']],
        'users'              => [['users_purged_at_index', 'purged_at']],
        'coupon_redemptions' => [['coupon_redemptions_user_index', 'user_id']],
    ];

    public function up()
    {
        $this->db->resetDataCache(); // earlier migrations in the same run added columns
        foreach (self::INDEXES as $table => $list) {
            if (!$this->db->tableExists($table)) {
                continue;
            }
            foreach ($list as [$name, $cols]) {
                $fields = array_map('trim', explode(',', $cols));
                $ok = true;
                foreach ($fields as $f) {
                    $ok = $ok && $this->db->fieldExists($f, $table);
                }
                if ($ok && !array_key_exists($name, $this->db->getIndexData($table))) {
                    $this->db->query('CREATE INDEX ' . $name . ' ON ' . $this->db->prefixTable($table) . ' (' . $cols . ')');
                }
            }
        }
    }

    public function down()
    {
        foreach (self::INDEXES as $table => $list) {
            if (!$this->db->tableExists($table)) {
                continue;
            }
            foreach ($list as [$name]) {
                if (!array_key_exists($name, $this->db->getIndexData($table))) {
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
}
