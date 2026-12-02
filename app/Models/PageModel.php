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

    // One page per slug (a UNIQUE index backs it), hence at most one ACTIVE page per slug.
    protected $validationRules = [
        'slug' => 'permit_empty|is_unique[pages.slug,id,{id}]',
    ];
    protected $validationMessages = [
        'slug' => ['is_unique' => 'معرف الرابط مستخدم بالفعل.'],
    ];

    /** The {id} placeholder of the slug rule needs the id of the row being updated. */
    public function update($id = null, $row = null): bool
    {
        if (is_scalar($id) && $id !== '') {
            $this->validationRules['slug'] = 'permit_empty|is_unique[pages.slug,id,' . (int) $id . ']';
        }

        return parent::update($id, $row);
    }
}
