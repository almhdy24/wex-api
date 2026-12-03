<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * One banner source for both clients. Placements become client-neutral:
 *   web_hero -> home_hero, web_strip -> home_strip, web_inline -> store_inline,
 * and those rows get platform='web' so a banner that was website-only stays website-only (app unchanged).
 * Idempotent (only legacy names are touched). Also bumps `promotions_version` so clients revalidate.
 * down() is best effort: it cannot tell a migrated row from a web-only banner created later, so every
 * platform='web' row in the three neutral placements goes back to its legacy name.
 */
class RenameWebBannerPlacementsToNeutral extends Migration
{
    private const MAP = ['web_hero' => 'home_hero', 'web_strip' => 'home_strip', 'web_inline' => 'store_inline'];

    public function up()
    {
        if (!$this->db->tableExists('promotions')) {
            return;
        }
        $total = 0;
        foreach (self::MAP as $old => $new) {
            $n = (int) $this->db->table('promotions')->where('placement', $old)->countAllResults();
            if ($n > 0) {
                $this->db->table('promotions')->where('placement', $old)->set(['placement' => $new, 'platform' => 'web'])->update();
                $total += $n;
            }
            log_message('info', "promotions placement {$old} -> {$new}: {$n} row(s), platform set to web");
        }
        if ($total > 0) {
            $this->bump();
        }
    }

    public function down()
    {
        if (!$this->db->tableExists('promotions')) {
            return;
        }
        foreach (self::MAP as $old => $new) {
            $n = (int) $this->db->table('promotions')->where('placement', $new)->where('platform', 'web')->countAllResults();
            if ($n > 0) {
                $this->db->table('promotions')->where('placement', $new)->where('platform', 'web')->set(['placement' => $old])->update();
            }
            log_message('info', "promotions placement {$new} (web) -> {$old}: {$n} row(s)");
        }
        $this->bump();
    }

    private function bump(): void
    {
        if (!$this->db->tableExists('settings')) {
            return;
        }
        $now = gmdate('Y-m-d H:i:s');
        $row = $this->db->table('settings')->where('key', 'promotions_version')->get()->getRowArray();
        if ($row) {
            $this->db->table('settings')->where('key', 'promotions_version')->update(['value' => (string) ((int) $row['value'] + 1), 'updated_at' => $now]);
        } else {
            $this->db->table('settings')->insert(['key' => 'promotions_version', 'value' => '1', 'updated_at' => $now]);
        }
    }
}
