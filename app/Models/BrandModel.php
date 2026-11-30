<?php

namespace App\Models;

use App\Entities\Brand;
use CodeIgniter\Model;

class BrandModel extends Model
{
    protected $table            = 'brands';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = Brand::class;
    protected $protectFields    = true;
    protected $allowedFields    = [
        'name',
        'slug',
        'is_active',
        'media_id',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';
}
