<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Libraries\ArabicSearch;
use CodeIgniter\Database\Migration;

/**
 * Additive (admin orders/customers search, docs/HOSTING-LIMITS.md rule 5):
 * - users.name_search: normalised Arabic copy of users.name (backfilled in chunks of 200) so a name search is one
 *   indexed-prefix-free LIKE on a short column instead of per-row text functions. Kept current by UserModel callbacks.
 * - payment_proofs (order_id, created_at): "latest proof older than N hours" (SLA filter) without scanning.
 * Rollback: down() drops only what is created here (SQLite and MySQL safe).
 */
class AddUserNameSearchAndProofIndex extends Migration
{
    private const INDEX = 'payment_proofs_order_created_index';

    public function up()
    {
        $this->db->resetDataCache(); // column/index lists may be cached from before another migration in this run
        if ($this->db->tableExists('users') && !$this->db->fieldExists('name_search', 'users')) {
            $this->forge->addColumn('users', [
                'name_search' => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true],
            ]);
            $last = 0;
            do {
                $rows = $this->db->table('users')->select('id, name')->where('id >', $last)->orderBy('id', 'ASC')->limit(200)->get()->getResultArray();
                foreach ($rows as $r) {
                    $this->db->table('users')->where('id', (int) $r['id'])->update(['name_search' => ArabicSearch::normalize((string) $r['name'])]);
                    $last = (int) $r['id'];
                }
            } while (count($rows) === 200);
        }
        if ($this->db->tableExists('payment_proofs') && !array_key_exists(self::INDEX, $this->db->getIndexData('payment_proofs'))) {
            $this->db->query('CREATE INDEX ' . self::INDEX . ' ON ' . $this->db->prefixTable('payment_proofs') . ' (order_id, created_at)');
        }
    }

    public function down()
    {
        $this->db->resetDataCache();
        if ($this->db->tableExists('payment_proofs') && array_key_exists(self::INDEX, $this->db->getIndexData('payment_proofs'))) {
            $this->db->DBDriver === 'SQLite3'
                ? $this->db->query('DROP INDEX IF EXISTS ' . self::INDEX)
                : $this->db->query('DROP INDEX ' . self::INDEX . ' ON ' . $this->db->prefixTable('payment_proofs'));
        }
        if ($this->db->tableExists('users') && $this->db->fieldExists('name_search', 'users')) {
            // plain DDL: CI's SQLite dropColumn rebuild silently keeps the column; MySQL and SQLite >= 3.35 both support this
            $this->db->query('ALTER TABLE ' . $this->db->prefixTable('users') . ' DROP COLUMN name_search');
            $this->db->resetDataCache();
        }
    }
}
