<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Round C.1 D2: the trust strip defaults change from the old three points (السعر بالجنيه / الدفع بالتحويل / الاستلام
 * والتوصيل) to عاين الجهاز عند الاستلام / ادفع بالتحويل البنكي / استلام من المحل أو توصيل, each with a policy target.
 * A stored `trust_points` setting is replaced ONLY when it is still exactly the old default list; an owner-edited list
 * is left alone. Unsaved settings need nothing (the code defaults apply). Idempotent; down() restores the old list
 * only while the new default list is stored.
 */
class UpdateTrustPointsDefaults extends Migration
{
    private const OLD = [
        ['icon' => 'banknote', 'title' => 'السعر بالجنيه', 'sub' => 'يُثبَّت {duration} بعد الطلب', 'active' => true],
        ['icon' => 'landmark', 'title' => 'الدفع بالتحويل', 'sub' => 'يُؤكَّد بعد التحقق من الإشعار', 'active' => true],
        ['icon' => 'map-pin', 'title' => 'الاستلام والتوصيل', 'sub' => '{address}', 'active' => true],
    ];

    private const NEW = [
        ['icon' => 'shield-check', 'title' => 'عاين الجهاز عند الاستلام', 'sub' => '', 'target' => 'returns', 'active' => true],
        ['icon' => 'landmark', 'title' => 'ادفع بالتحويل البنكي', 'sub' => 'يُؤكَّد بعد التحقق من الإشعار', 'target' => 'terms', 'active' => true],
        ['icon' => 'truck', 'title' => 'استلام من المحل أو توصيل', 'sub' => '{address}', 'target' => 'delivery', 'active' => true],
    ];

    public function up()
    {
        $this->swap(self::OLD, self::NEW);
    }

    public function down()
    {
        $this->swap(self::NEW, self::OLD);
    }

    /** @param list<array<string,mixed>> $from @param list<array<string,mixed>> $to */
    private function swap(array $from, array $to): void
    {
        if (!$this->db->tableExists('settings')) {
            return;
        }
        $row = $this->db->table('settings')->select('value')->where('key', 'trust_points')->get()->getRowArray();
        if (!$row) {
            return;
        }
        $stored = json_decode((string) $row['value'], true);
        if (!is_array($stored) || $this->canonical($stored) !== $this->canonical($from)) {
            return;
        }
        $this->db->table('settings')->where('key', 'trust_points')->update([
            'value'      => json_encode($to, JSON_UNESCAPED_UNICODE),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /** @param array<int,mixed> $list */
    private function canonical(array $list): string
    {
        $out = [];
        foreach ($list as $p) {
            if (!is_array($p)) {
                return '';
            }
            ksort($p);
            $out[] = $p;
        }

        return (string) json_encode($out, JSON_UNESCAPED_UNICODE);
    }
}
