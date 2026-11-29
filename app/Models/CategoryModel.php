<?php

namespace App\Models;

use App\Entities\Category;
use CodeIgniter\Model;

class CategoryModel extends Model
{
    protected $table            = 'categories';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = Category::class;
    protected $protectFields    = true;
    protected $allowedFields    = [
        'name_ar',
        'name_en',
        'slug',
        'sort_order',
        'is_active',
    ];

    protected $afterInsert = ['flushSpecCache'];
    protected $afterUpdate = ['flushSpecCache'];
    protected $afterDelete = ['flushSpecCache'];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    /** The spec catalog cache embeds category ids/names/slugs. */
    protected function flushSpecCache(array $data): array
    {
        \App\Services\SpecSchemaService::flush();
        return $data;
    }
}
