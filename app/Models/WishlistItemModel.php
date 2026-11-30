<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

class WishlistItemModel extends Model
{
    protected $table         = 'wishlist_items';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['user_id', 'product_id', 'created_at'];
    protected $useTimestamps = false;

    /** @return list<int> newest first */
    public function productIdsFor(int $userId, int $limit = 200): array
    {
        $rows = $this->select('product_id')->where('user_id', $userId)->orderBy('id', 'DESC')->findAll($limit);
        return array_map(static fn ($r) => (int) $r['product_id'], $rows);
    }

    public function countFor(int $userId): int
    {
        return $this->where('user_id', $userId)->countAllResults();
    }
}
