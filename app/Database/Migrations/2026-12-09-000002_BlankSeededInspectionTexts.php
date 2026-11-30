<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Rows still holding the old default inspection title/text become empty; owner-edited values stay. down() restores them for empty rows. */
class BlankSeededInspectionTexts extends Migration
{
    private const DEFAULTS = [
        'policy_inspection_title' => 'استلام الأجهزة',
        'policy_inspection'       => 'أجهزة مستوردة؛ يتأكد المشتري من مطابقة الجهاز ومواصفاته الفنية عند الاستلام.',
    ];

    public function up()
    {
        if (!$this->db->tableExists('settings')) {
            return;
        }
        foreach (self::DEFAULTS as $key => $text) {
            $this->db->table('settings')->where('key', $key)->where('value', $text)->update(['value' => '']);
        }
    }

    public function down()
    {
        if (!$this->db->tableExists('settings')) {
            return;
        }
        foreach (self::DEFAULTS as $key => $text) {
            $this->db->table('settings')->where('key', $key)->where('value', '')->update(['value' => $text]);
        }
    }
}
