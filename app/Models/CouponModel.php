<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

class CouponModel extends Model
{
    protected $table         = 'coupons';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['code', 'type', 'value', 'min_total', 'max_uses', 'used_count', 'per_user_limit', 'starts_at', 'ends_at', 'active', 'created_at', 'updated_at'];
    protected $useTimestamps = false;

    /** @return array<string,mixed>|null */
    public function findByCode(string $code): ?array
    {
        return $this->where('code', $code)->first();
    }

    /** Atomic usage claim (takes the row write lock until commit); true when a use was available. */
    public function claimUse(int $id, string $now): bool
    {
        $this->db->query(
            'UPDATE coupons SET used_count = used_count + 1, updated_at = ? WHERE id = ? AND active = 1 AND (max_uses IS NULL OR used_count < max_uses)',
            [$now, $id]
        );

        return $this->db->affectedRows() === 1;
    }

    public function releaseUse(int $id, string $now): void
    {
        $this->db->query('UPDATE coupons SET used_count = used_count - 1, updated_at = ? WHERE id = ? AND used_count > 0', [$now, $id]);
    }
}
