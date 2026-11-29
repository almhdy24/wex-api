<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

class ProductTypeModel extends Model
{
    protected $table            = 'product_types';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $protectFields    = true;
    protected $allowedFields    = ['category_id', 'key', 'label_ar', 'icon', 'sort', 'is_active'];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    /** @return array<int,array<string,mixed>> */
    public function forCategory(int $categoryId, bool $onlyActive = true): array
    {
        $b = $this->where('category_id', $categoryId);
        if ($onlyActive) {
            $b->where('is_active', 1);
        }
        return $b->orderBy('sort', 'ASC')->orderBy('id', 'ASC')->findAll();
    }
}
