<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Round C 5.1. Additive and idempotent:
 *  - products.final_price_sdg (nullable): the stored final customer price, filled by ProductService on save and
 *    by `php spark prices:recompute` (NULL = stale, recomputed in chunks). Reads still go through
 *    PriceService::finalSdg, so a stale value is never served.
 *  - settings.price_rounding_step = 5000 when the key does not exist (an existing value is never overwritten).
 * down() drops the column and removes the setting only if it still holds the seeded default.
 */
class AddFinalPriceAndRoundingStep extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('products') && !$this->db->fieldExists('final_price_sdg', 'products')) {
            $this->forge->addColumn('products', [
                'final_price_sdg' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            ]);
        }
        if ($this->db->tableExists('settings')
            && $this->db->table('settings')->where('key', 'price_rounding_step')->countAllResults() === 0) {
            $this->db->table('settings')->insert([
                'key'        => 'price_rounding_step',
                'value'      => '5000',
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }
    }

    public function down()
    {
        if ($this->db->tableExists('products') && $this->db->fieldExists('final_price_sdg', 'products')) {
            $this->forge->dropColumn('products', 'final_price_sdg');
        }
        if ($this->db->tableExists('settings')) {
            $this->db->table('settings')->where('key', 'price_rounding_step')->where('value', '5000')->delete();
        }
    }
}
