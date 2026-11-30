<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

/** Data access for the media library (soft delete through deleted_at, handled by MediaService). */
class MediaAssetModel extends Model
{
    protected $table            = 'media_assets';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $allowedFields    = [
        'kind', 'original_path', 'thumb_path', 'card_path', 'variants', 'width', 'height', 'bytes', 'sha256',
        'original_name', 'alt_ar', 'title', 'tags', 'uploaded_by', 'created_at', 'deleted_at',
    ];
    protected $useTimestamps    = false;

    public function findBySha(string $sha): ?array
    {
        return $this->where('sha256', $sha)->first();
    }

    /** @return array{count:int,bytes:int} live (not deleted) assets */
    public function totals(): array
    {
        $r = $this->db->table($this->table)->select('COUNT(*) AS n, COALESCE(SUM(bytes),0) AS b', false)
            ->where('deleted_at', null)->get()->getRowArray();

        return ['count' => (int) ($r['n'] ?? 0), 'bytes' => (int) ($r['b'] ?? 0)];
    }

    /** @return array{count:int,bytes:int} soft-deleted assets still on disk */
    public function trashTotals(): array
    {
        $r = $this->db->table($this->table)->select('COUNT(*) AS n, COALESCE(SUM(bytes),0) AS b', false)
            ->where('deleted_at IS NOT NULL', null, false)->get()->getRowArray();

        return ['count' => (int) ($r['n'] ?? 0), 'bytes' => (int) ($r['b'] ?? 0)];
    }
}
