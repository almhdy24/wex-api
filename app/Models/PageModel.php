<?php

namespace App\Models;

use App\Entities\Page;
use CodeIgniter\Model;

class PageModel extends Model
{
    protected $table            = 'pages';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = Page::class;
    protected $protectFields    = true;
    protected $allowedFields    = [
        'slug',
        'title',
        'body',
        'is_active',
        'media_id',
        'effective_date',
        'title_en',
        'body_en',
        'seeded_hash',
        'edited_at',
        'created_at',
        'updated_at',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';
}
