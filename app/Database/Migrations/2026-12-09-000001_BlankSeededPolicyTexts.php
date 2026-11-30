<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Policy texts the code once invented are not served as the owner's facts: rows still holding exactly those
 * default texts become empty. Owner-edited values are untouched. Additive data change; down() restores them.
 */
class BlankSeededPolicyTexts extends Migration
{
    private const DEFAULTS = [
        'delivery_notes' => ['التوصيل حسب المنطقة المختارة عند الطلب.', 'التوصيل متاح داخل ولاية الخرطوم والولايات المحددة.'],
        'policy_pickup'  => ['يمكنك استلام الجهاز من المحل بعد تأكيد الطلب.'],
        'policy_return'  => ['نظراً لطبيعة الأجهزة المستوردة، يتم الاستلام والتأكد من الجهاز عند الاستلام.', 'افحص الجهاز وتأكد من مواصفاته عند الاستلام.'],
    ];

    public function up()
    {
        if (!$this->db->tableExists('settings')) {
            return;
        }
        foreach (self::DEFAULTS as $key => $texts) {
            $this->db->table('settings')->where('key', $key)->whereIn('value', $texts)->update(['value' => '']);
        }
    }

    public function down()
    {
        // Only the seeded default of delivery_notes existed in the database; restore it for empty rows.
        if ($this->db->tableExists('settings')) {
            $this->db->table('settings')->where('key', 'delivery_notes')->where('value', '')
                ->update(['value' => self::DEFAULTS['delivery_notes'][0]]);
        }
    }
}
