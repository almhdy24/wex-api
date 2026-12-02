<?php

namespace App\Models;

use App\Entities\Product;
use CodeIgniter\Model;

class ProductModel extends Model
{
    use \App\Models\Concerns\MarksSnapshotsDirty;

    protected $afterInsert = ['markSnapshotsDirty'];
    protected $afterUpdate = ['markSnapshotsDirty'];
    protected $afterDelete = ['markSnapshotsDirty'];

    protected $table            = 'products';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = Product::class;
    protected $useSoftDeletes   = true;
    protected $protectFields    = true;
    protected $allowedFields    = [
        'type',
        'category_id',
        'brand_id',
        'name',
        'slug',
        'short_description',
        'description',
        'condition',
        'price_aed',
        'specs',
        'subcategory',
        'compare_at_price',
        'spec_data',
        'specs_legacy',
        'needs_review',
        'is_draft',
        'warranty_text',
        'condition_grade',
        'condition_notes',
        'final_price_sdg',
        'warranty_days',
        'included_items',
        'private_notes',
        'serial_number',
        'sku',
        'stock_quantity',
        'is_active',
        'is_featured',
        'search_text',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';
    protected $deletedField  = 'deleted_at';
}
