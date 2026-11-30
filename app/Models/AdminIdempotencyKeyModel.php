<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

class AdminIdempotencyKeyModel extends Model
{
    protected $table         = 'admin_idempotency_keys';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['user_id', 'scope', 'key_value', 'request_hash', 'status', 'response_json', 'created_at', 'expires_at'];
    protected $useTimestamps = false;

    public function findKey(int $userId, string $scope, string $key): ?array
    {
        return $this->where(['user_id' => $userId, 'scope' => $scope, 'key_value' => $key])->first();
    }

    /** Claims the key: true when this call inserted the row, false when it already exists (unique index decides races). */
    public function claim(int $userId, string $scope, string $key, string $hash, string $now, string $expires): bool
    {
        try {
            $this->db->table($this->table)->insert([
                'user_id' => $userId, 'scope' => $scope, 'key_value' => $key, 'request_hash' => $hash,
                'status' => 'pending', 'created_at' => $now, 'expires_at' => $expires,
            ]);
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    public function purgeExpired(string $now, int $limit = 500): int
    {
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $this->db->table($this->table)->select('id')->where('expires_at <', $now)->limit($limit)->get()->getResultArray());
        if ($ids === []) {
            return 0;
        }
        $this->db->table($this->table)->whereIn('id', $ids)->delete();

        return count($ids);
    }
}
