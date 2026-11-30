<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Additive: account deletion life cycle.
 * users.deletion_requested_at / deletion_scheduled_at (purge date) / purged_at;
 * orders.anonymized_at (PII stripped) / totals_only_at (reduced after the retention period).
 * Every column is guarded by fieldExists so a re-run or a partial earlier run is harmless.
 */
class AddAccountDeletionColumns extends Migration
{
    private const USER_COLUMNS  = ['deletion_requested_at', 'deletion_scheduled_at', 'purged_at'];
    private const ORDER_COLUMNS = ['anonymized_at', 'totals_only_at'];
    private const USERS_INDEX   = 'users_deletion_scheduled_idx';

    public function up()
    {
        $this->add('users', self::USER_COLUMNS);
        $this->add('orders', self::ORDER_COLUMNS);

        if ($this->db->tableExists('users') && !array_key_exists(self::USERS_INDEX, $this->db->getIndexData('users'))) {
            $table = $this->db->prefixTable('users');
            $this->db->query('CREATE INDEX ' . self::USERS_INDEX . " ON {$table} (deletion_scheduled_at)");
        }
    }

    public function down()
    {
        if ($this->db->tableExists('users') && array_key_exists(self::USERS_INDEX, $this->db->getIndexData('users'))) {
            $table = $this->db->prefixTable('users');
            $this->db->DBDriver === 'SQLite3'
                ? $this->db->query('DROP INDEX IF EXISTS ' . self::USERS_INDEX)
                : $this->db->query('DROP INDEX ' . self::USERS_INDEX . " ON {$table}");
        }
        foreach ([['users', self::USER_COLUMNS], ['orders', self::ORDER_COLUMNS]] as [$table, $cols]) {
            if (!$this->db->tableExists($table)) {
                continue;
            }
            foreach ($cols as $c) {
                if ($this->db->fieldExists($c, $table)) {
                    $this->forge->dropColumn($table, $c);
                }
            }
        }
    }

    /** @param list<string> $cols */
    private function add(string $table, array $cols): void
    {
        if (!$this->db->tableExists($table)) {
            return;
        }
        foreach ($cols as $c) {
            if (!$this->db->fieldExists($c, $table)) {
                $this->forge->addColumn($table, [$c => ['type' => 'DATETIME', 'null' => true]]);
            }
        }
    }
}
