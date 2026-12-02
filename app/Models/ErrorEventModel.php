<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

/**
 * Data access for error_events. Rows are written by ErrorEventService only (already sanitised).
 */
class ErrorEventModel extends Model
{
    protected $table            = 'error_events';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useTimestamps    = false;
    protected $allowedFields    = [
        'ref', 'created_at', 'method', 'path', 'status', 'exception_class', 'safe_message', 'user_id',
        'app_version', 'platform', 'duration_ms', 'ip_hash', 'repeat_count',
    ];

    /** Every column of the table (a test pins this list: no secret column may ever be added silently). */
    public const COLUMNS = [
        'id', 'ref', 'created_at', 'method', 'path', 'status', 'exception_class', 'safe_message', 'user_id',
        'app_version', 'platform', 'duration_ms', 'ip_hash', 'repeat_count',
    ];

    /**
     * Inserts the row; when the ref already exists (client re-sent the same id) the first row is kept and only
     * repeat_count is bumped. Never throws on a duplicate.
     *
     * @param array<string,mixed> $row
     * @return bool true when a new row was written, false when it was a repeat
     */
    public function record(array $row): bool
    {
        $builder = $this->db->table($this->table)->ignore(true);
        $builder->insert(array_intersect_key($row, array_flip($this->allowedFields)));
        if ($this->db->affectedRows() > 0) {
            return true;
        }
        $this->db->table($this->table)->where('ref', (string) $row['ref'])->set('repeat_count', 'repeat_count + 1', false)->update();

        return false;
    }

    /** @return array<string,mixed>|null */
    public function findByRef(string $ref): ?array
    {
        return $this->where('ref', $ref)->first();
    }

    /** Applies validated list filters (status, created_at and path prefix are cheap on a 30-day table). */
    public function applyFilters(array $f): static
    {
        if (!empty($f['status'])) {
            $this->where('status', (int) $f['status']);
        }
        if (!empty($f['endpoint'])) {
            $this->like('path', (string) $f['endpoint'], 'after');
        }
        if (!empty($f['app_version'])) {
            $this->where('app_version', (string) $f['app_version']);
        }
        if (!empty($f['platform'])) {
            $this->where('platform', (string) $f['platform']);
        }
        if (!empty($f['created_from_utc'])) {
            $this->where('created_at >=', $f['created_from_utc']);
        }
        if (!empty($f['created_before_utc'])) {
            $this->where('created_at <', $f['created_before_utc']);
        }

        return $this;
    }

    /** Deletes up to $chunk rows older than $cutoff (UTC 'Y-m-d H:i:s'); returns the number deleted. */
    public function pruneChunk(string $cutoff, int $chunk): int
    {
        $ids = array_map(
            static fn (array $r): int => (int) $r['id'],
            $this->db->table($this->table)->select('id')->where('created_at <', $cutoff)->orderBy('id', 'ASC')->limit($chunk)->get()->getResultArray()
        );
        if ($ids === []) {
            return 0;
        }
        $this->db->table($this->table)->whereIn('id', $ids)->delete();

        return max(0, $this->db->affectedRows());
    }
}
