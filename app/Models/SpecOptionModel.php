<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

class SpecOptionModel extends Model
{
    protected $table            = 'spec_options';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $protectFields    = true;
    protected $allowedFields    = ['field_id', 'value', 'label_ar', 'sort', 'is_active', 'is_custom'];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    /** @return array<int,array<string,mixed>> */
    public function forFields(array $fieldIds, bool $onlyActive = true): array
    {
        if ($fieldIds === []) {
            return [];
        }
        $b = $this->whereIn('field_id', $fieldIds);
        if ($onlyActive) {
            $b->where('is_active', 1);
        }
        return $b->orderBy('sort', 'ASC')->orderBy('id', 'ASC')->findAll();
    }
}
