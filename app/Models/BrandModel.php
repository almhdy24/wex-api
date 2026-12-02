<?php

namespace App\Models;

use App\Entities\Brand;
use CodeIgniter\Model;

class BrandModel extends Model
{
    use \App\Models\Concerns\MarksSnapshotsDirty;

    protected $afterInsert = ['markSnapshotsDirty'];
    protected $afterUpdate = ['markSnapshotsDirty'];
    protected $afterDelete = ['markSnapshotsDirty'];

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

    /** Public list payload (GET /brands and the brands snapshot): active brands by name. */
    public function publicPayload(): array
    {
        $brands = $this->where('is_active', 1)
            ->orderBy('name', 'ASC')
            ->findAll();

        return array_map(static fn ($br) => [
            'id'   => (int) $br->id,
            'name' => $br->name,
            'slug' => $br->slug,
        ], $brands);
    }
}
