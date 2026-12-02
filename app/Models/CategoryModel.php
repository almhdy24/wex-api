<?php

namespace App\Models;

use App\Entities\Category;
use CodeIgniter\Model;

class CategoryModel extends Model
{
    use \App\Models\Concerns\MarksSnapshotsDirty;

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

    protected $afterInsert = ['flushSpecCache', 'markSnapshotsDirty'];
    protected $afterUpdate = ['flushSpecCache', 'markSnapshotsDirty'];
    protected $afterDelete = ['flushSpecCache', 'markSnapshotsDirty'];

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

    /** Public list payload (GET /categories and the categories snapshot): active categories in sort order. */
    public function publicPayload(): array
    {
        $categories = $this->where('is_active', 1)
            ->orderBy('sort_order', 'ASC')
            ->findAll();

        return array_map(static fn ($c) => [
            'id'         => (int) $c->id,
            'name_ar'    => $c->name_ar,
            'name_en'    => $c->name_en,
            'slug'       => $c->slug,
            'sort_order' => (int) $c->sort_order,
        ], $categories);
    }
}
