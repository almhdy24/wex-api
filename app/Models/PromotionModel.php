<?php

namespace App\Models;

use CodeIgniter\Model;

class PromotionModel extends Model
{
    use \App\Models\Concerns\MarksSnapshotsDirty;

    protected $afterInsert = ['markSnapshotsDirty'];
    protected $afterUpdate = ['markSnapshotsDirty'];
    protected $afterDelete = ['markSnapshotsDirty'];

    protected $table            = 'promotions';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $protectFields    = true;
    protected $allowedFields    = [
        'placement', 'title', 'subtitle', 'badge_text', 'cta_label', 'action_type', 'action_value',
        'layout', 'theme', 'image_path', 'image_alt', 'media_id', 'show_countdown', 'platform', 'priority',
        'is_active', 'starts_at', 'ends_at', 'views', 'clicks', 'created_at', 'updated_at',
    ];
    protected $useTimestamps = false;
}
