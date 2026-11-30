<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

class EmailUsageModel extends Model
{
    protected $table         = 'email_usage';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['period_type', 'period', 'class', 'sent'];
    protected $useTimestamps = false;

    /** Atomic increment (insert-or-update inside one transaction; the unique key stops duplicate rows). */
    public function bump(string $type, string $period, string $class): void
    {
        $db = $this->db;
        $db->transStart();
        $db->table($this->table)->where(['period_type' => $type, 'period' => $period, 'class' => $class])
            ->set('sent', 'sent + 1', false)->update();
        if ($db->affectedRows() === 0) {
            try {
                $db->table($this->table)->insert(['period_type' => $type, 'period' => $period, 'class' => $class, 'sent' => 1]);
            } catch (\Throwable) { // lost a race with a parallel insert: increment instead
                $db->table($this->table)->where(['period_type' => $type, 'period' => $period, 'class' => $class])
                    ->set('sent', 'sent + 1', false)->update();
            }
        }
        $db->transComplete();
    }

    /** @return array<string,int> sent per class for one period */
    public function forPeriod(string $type, string $period): array
    {
        $out = ['otp' => 0, 'other' => 0, 'test' => 0];
        foreach ($this->db->table($this->table)->where(['period_type' => $type, 'period' => $period])->get()->getResultArray() as $r) {
            $out[(string) $r['class']] = (int) $r['sent'];
        }

        return $out;
    }

    public function purgeBefore(string $day): int
    {
        $this->db->table($this->table)->where('period <', $day)->delete();

        return max(0, $this->db->affectedRows());
    }
}
