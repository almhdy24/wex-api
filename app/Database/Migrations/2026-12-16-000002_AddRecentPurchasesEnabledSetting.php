<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Round C.5: `recent_purchases_enabled` replaces `ticker_enabled` (the old row is kept so a rollback is trivial).
 * The value is copied once from the old row; with no old row the feed stays OFF. Additive and idempotent.
 *
 * There is no table of free-text/fake recent-purchase entries: the feed is derived from real orders
 * (see RecentPurchasesService), so no rows had to be removed and no JSON report was needed.
 */
class AddRecentPurchasesEnabledSetting extends Migration
{
    public function up()
    {
        if (!$this->db->tableExists('settings') || $this->db->table('settings')->where('key', 'recent_purchases_enabled')->countAllResults() > 0) {
            return;
        }
        $old = $this->db->table('settings')->where('key', 'ticker_enabled')->get()->getRowArray();
        $val = $old !== null && !in_array(strtolower(trim((string) $old['value'])), ['0', '', 'false', 'off', 'no'], true) ? '1' : '0';
        $this->db->table('settings')->insert(['key' => 'recent_purchases_enabled', 'value' => $val, 'updated_at' => gmdate('Y-m-d H:i:s')]);
    }

    public function down()
    {
        if ($this->db->tableExists('settings')) {
            $this->db->table('settings')->where('key', 'recent_purchases_enabled')->delete();
        }
    }
}
