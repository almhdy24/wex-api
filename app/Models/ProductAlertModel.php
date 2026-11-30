<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

class ProductAlertModel extends Model
{
    protected $table         = 'product_alerts';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['user_id', 'product_id', 'type', 'target_price', 'baseline_price_aed', 'created_at', 'notified_at'];
    protected $useTimestamps = false;

    /** Atomically claims an alert for notification: true for exactly one caller. */
    public function claim(int $id, string $now): bool
    {
        $this->db->query('UPDATE product_alerts SET notified_at = ? WHERE id = ? AND notified_at IS NULL', [$now, $id]);
        return $this->db->affectedRows() === 1;
    }

    public function release(int $id): void
    {
        $this->db->query('UPDATE product_alerts SET notified_at = NULL WHERE id = ?', [$id]);
    }

    /** @return list<array<string,mixed>> */
    public function listFor(int $userId, int $limit = 100): array
    {
        return $this->where('user_id', $userId)->orderBy('id', 'DESC')->findAll($limit);
    }

    /** @return list<array<string,mixed>> pending alerts joined with their product, optionally for one product */
    public function pending(?int $productId, int $limit): array
    {
        $b = $this->db->table('product_alerts a')
            ->select('a.id, a.user_id, a.product_id, a.type, a.target_price, a.baseline_price_aed, p.name, p.slug, p.price_aed, p.stock_quantity')
            ->join('products p', 'p.id = a.product_id AND p.deleted_at IS NULL AND p.is_active = 1')
            ->where('a.notified_at IS NULL');
        if ($productId !== null) {
            $b->where('a.product_id', $productId);
        }
        return $b->orderBy('a.id', 'ASC')->limit($limit)->get()->getResultArray();
    }
}
