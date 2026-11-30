<?php

namespace App\Models;

use App\Entities\User;
use CodeIgniter\Model;

class UserModel extends Model
{
    protected $table            = 'users';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = User::class;
    protected $useSoftDeletes   = true;
    protected $protectFields    = true;
    protected $allowedFields    = [
        'name',
        'email',
        'phone',
        'google_id',
        'avatar_url',
        'role',
        'email_verified_at',
        'email_notifications',
        'is_active',
        'last_login_at',
        'name_search',
    ];

    protected $beforeInsert = ['fillNameSearch'];
    protected $beforeUpdate = ['fillNameSearch'];

    protected bool $allowEmptyInserts = false;

    // Dates
    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';
    protected $deletedField  = 'deleted_at';

    /** Keeps the normalised search copy of the name in step with every write made through the model. */
    protected function fillNameSearch(array $data): array
    {
        if (isset($data['data']['name']) && is_string($data['data']['name'])) {
            $data['data']['name_search'] = mb_substr(\App\Libraries\ArabicSearch::normalize($data['data']['name']), 0, 200);
        }

        return $data;
    }
}
