<?php

namespace App\Models;

use App\Entities\Order;
use CodeIgniter\Model;
use Config\Wex;

class OrderModel extends Model
{
    protected $table            = 'orders';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = Order::class;
    protected $protectFields    = true;
    protected $allowedFields    = [
        'order_number',
        'user_id',
        'status',
        'delivery_type',
        'shipping_zone_id',
        'delivery_address',
        'delivery_phone',
        'customer_note',
        'rate_sdg_snapshot',
        'app_discount_percent_snapshot',
        'subtotal_aed',
        'subtotal_sdg',
        'discount_sdg',
        'delivery_fee_sdg',
        'total_sdg',
        'lock_expires_at',
        'courier_name',
        'courier_phone',
        'cancelled_reason',
        'ticker_hidden',
        'idempotency_key',
        'idempotency_hash',
        'coupon_id',
        'coupon_code',
        'coupon_discount_sdg',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    /**
     * Orders waiting for a staff review of their bank-transfer receipt: in payment_review with a pending proof
     * (an order counts once however many proof rows it has). Debug orders excluded. One query.
     */
    public function countPendingTransfers(): int
    {
        $pending = $this->db->escape(Wex::PROOF_STATUS_PENDING);

        return $this->where('status', Wex::ORDER_STATUS_PAYMENT_REVIEW)
            ->notLike('order_number', 'WEX-DBG-')
            ->where("EXISTS (SELECT 1 FROM payment_proofs pp WHERE pp.order_id = orders.id AND pp.status = {$pending})", null, false)
            ->countAllResults();
    }
}
