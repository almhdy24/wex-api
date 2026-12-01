<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Owner-confirmed policy values (2026-12-01): the settings must equal what the policy pages say.
 *  - account_deletion_grace_days = 14
 *  - order_retention_days = 1825 (the owner confirms it with the shop accountant)
 * Additive and idempotent: a key that already exists is never overwritten (an owner edit wins).
 * down() removes a key only while it still holds the seeded value.
 */
class SeedPolicyRetentionSettings extends Migration
{
    private const SEEDS = [
        'account_deletion_grace_days' => '14',
        'order_retention_days'        => '1825',
    ];

    public function up()
    {
        if (!$this->db->tableExists('settings')) {
            return;
        }
        foreach (self::SEEDS as $key => $value) {
            if ($this->db->table('settings')->where('key', $key)->countAllResults() === 0) {
                $this->db->table('settings')->insert([
                    'key'        => $key,
                    'value'      => $value,
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ]);
            }
        }
    }

    public function down()
    {
        if (!$this->db->tableExists('settings')) {
            return;
        }
        foreach (self::SEEDS as $key => $value) {
            $this->db->table('settings')->where('key', $key)->where('value', $value)->delete();
        }
    }
}
