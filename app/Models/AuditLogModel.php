<?php

namespace App\Models;

use App\Entities\AuditLog;
use CodeIgniter\Model;

class AuditLogModel extends Model
{
    protected $table            = 'audit_logs';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = AuditLog::class;
    protected $protectFields    = true;
    protected $allowedFields    = [
        'user_id',
        'action',
        'entity',
        'entity_id',
        'details',
        'ip',
        'created_at',
    ];

    protected $useTimestamps = false;

    /** Applies the validated list filters (every one is indexed: action, entity, user_id, created_at). */
    public function applyFilters(array $f): static
    {
        if (!empty($f['actions'])) {
            $this->groupStart();
            foreach ($f['actions'] as $a) {
                if (str_ends_with($a, '*')) {
                    $this->orLike('action', rtrim($a, '*'), 'after');
                } else {
                    $this->orWhere('action', $a);
                }
            }
            $this->groupEnd();
        }
        if (!empty($f['entity'])) {
            $this->where('entity', $f['entity']);
        }
        if (!empty($f['user_id'])) {
            $this->where('user_id', (int) $f['user_id']);
        }
        if (!empty($f['created_from_utc'])) {
            $this->where('created_at >=', $f['created_from_utc']);
        }
        if (!empty($f['created_before_utc'])) {
            $this->where('created_at <', $f['created_before_utc']);
        }

        return $this;
    }
}
