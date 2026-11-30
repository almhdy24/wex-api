<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

class CouponRedemptionModel extends Model
{
    protected $table         = 'coupon_redemptions';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['coupon_id', 'user_id', 'order_id', 'amount_sdg', 'created_at', 'released_at'];
    protected $useTimestamps = false;

    /** Live (not released) redemptions of a coupon by one user. */
    public function countForUser(int $couponId, int $userId): int
    {
        return $this->where('coupon_id', $couponId)->where('user_id', $userId)->where('released_at IS NULL')->countAllResults();
    }

    /** Marks the order's redemption released; true only for the call that did it (idempotent). */
    public function releaseForOrder(int $orderId, string $now): ?array
    {
        $row = $this->where('order_id', $orderId)->where('released_at IS NULL')->first();
        if (!$row) {
            return null;
        }
        $this->db->query('UPDATE coupon_redemptions SET released_at = ? WHERE id = ? AND released_at IS NULL', [$now, $row['id']]);

        return $this->db->affectedRows() === 1 ? $row : null;
    }
}
