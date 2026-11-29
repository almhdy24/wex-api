<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

class SpecFieldModel extends Model
{
    protected $table            = 'spec_fields';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $protectFields    = true;
    protected $allowedFields    = ['category_id', 'product_type_id', 'key', 'label_ar', 'type', 'unit', 'group_key', 'required', 'filterable', 'searchable', 'show_on_card', 'sort', 'help_ar', 'allow_other', 'is_active', 'is_private', 'min_value', 'max_value', 'max_length', 'visible_when', 'type_scope'];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    /** Fields applying to a category + optional product type (category-wide ones have NULL type). */
    public function forScope(int $categoryId, ?int $typeId, bool $onlyActive = true): array
    {
        $b = $this->where('category_id', $categoryId);
        $b->groupStart()->where('product_type_id', null);
        if ($typeId !== null) {
            $b->orWhere('product_type_id', $typeId);
        }
        $b->groupEnd();
        if ($onlyActive) {
            $b->where('is_active', 1);
        }
        return $b->orderBy('sort', 'ASC')->orderBy('id', 'ASC')->findAll();
    }

    /** Row lock for check-then-insert sequences inside a transaction (no-op on SQLite). */
    public function lockForUpdate(int $id): ?array
    {
        if ($this->db->DBDriver === 'SQLite3') {
            return $this->find($id);
        }
        $row = $this->db->query('SELECT * FROM ' . $this->db->protectIdentifiers($this->table, true) . ' WHERE id = ? FOR UPDATE', [$id])->getRowArray();
        return $row ?: null;
    }
}
